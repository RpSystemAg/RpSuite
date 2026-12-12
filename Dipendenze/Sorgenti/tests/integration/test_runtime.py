import hashlib
import json
import sys
from pathlib import Path
from tempfile import TemporaryDirectory
from uuid import uuid4

sys.path.insert(0, str(Path(sys.argv[1]).resolve()))
from rp_local_agent.browser_provider import BrowserProvider
from rp_local_agent.db import Database
from rp_local_agent.dispatcher import Dispatcher
from rp_local_agent.fs_provider import FilesystemProvider
from rp_local_agent.path_policy import RootPolicy
from rp_local_agent.registry_provider import SkillWorkflowRegistry
from rp_local_agent.supervisor import DurableObjectiveSupervisor
from rp_local_agent.worker import OutboundWorker
from rp_local_agent.workflow_executor import WorkflowExecutor


class Transport:
    def __init__(self):
        self.completions = {}
        self.failures = {}
        self.interrupt_completion = True
        self.images = {}

    def creds(self):
        return {'site_url': 'https://store.invalid', 'device_id': 'local-test'}

    def running(self, *args, **kwargs):
        pass

    def task_heartbeat(self, *args, **kwargs):
        return {'ok': True}

    def complete(self, tid, lease, result, receipt=None, **kwargs):
        if self.interrupt_completion:
            self.interrupt_completion = False
            raise ConnectionError('fixture received no delivery acknowledgement')
        self.completions[tid] = {'result': result, 'receipt': receipt}

    def fail(self, tid, lease, error, **kwargs):
        self.failures[tid] = error

    def upload_observation_screenshot(self, task_id, lease, image, *, expected_pairing):
        assert lease and expected_pairing
        self.images[task_id] = image
        return {'artifact_id': 'a' * 32, 'task_id': task_id, 'bytes': len(image),
                'sha256': hashlib.sha256(image).hexdigest(), 'mime_type': 'image/png'}


def task(action, **arguments):
    return {'task_uuid': str(uuid4()), 'lease_token': str(uuid4()), 'executor_role': 'local_agent',
            'action': f'local.playwright.{action}', 'arguments': {'_prstudio_owner_hash': 'a' * 64, **arguments}}


with TemporaryDirectory(dir=Path(__file__).resolve().parent) as directory:
    root = Path(directory)
    db = Database(root / 'agent.sqlite3')
    browser = BrowserProvider(root)
    transport = Transport()
    registry = SkillWorkflowRegistry(db)
    supervisor = DurableObjectiveSupervisor(db)
    dispatcher = Dispatcher(FilesystemProvider(RootPolicy((root,))), None, browser, None, registry)
    dispatcher.workflow_executor = WorkflowExecutor(registry, supervisor, dispatcher)
    worker = OutboundWorker(transport, None, dispatcher, supervisor)
    try:
        launch = task('launch')
        worker._handle(launch)
        assert not transport.completions and len(browser._standalone_owners) == 1
        worker._handle(launch)
        launch_proof = transport.completions[launch['task_uuid']]
        sid = launch_proof['result']['session_id']
        assert len(browser._standalone_owners) == 1
        assert launch_proof['receipt']['task_id'] == launch['task_uuid']
        assert launch_proof['receipt']['readback']['url'] == 'about:blank'

        def install_fixture():
            context = browser._contexts[sid]
            context.route('https://fixture.invalid/redirect', lambda route: route.fulfill(status=200, content_type='text/html', body='<script>history.replaceState(null,"","/changed")</script>'))
            context.route('https://fixture.invalid/', lambda route: route.fulfill(status=200, content_type='text/html', body='<h1>Playwright worker</h1><button onclick="document.querySelector(\'h1\').innerText=\'Changed\'">Change</button>'))

        browser._call(install_fixture)
        navigation = task('navigate', session_id=sid, url='https://fixture.invalid/')
        worker._handle(navigation)
        nav_proof = transport.completions[navigation['task_uuid']]
        assert nav_proof['receipt']['readback']['url'] == 'https://fixture.invalid/'
        assert nav_proof['receipt']['verified'] is True

        observation = task('observe', session_id=sid, selector='h1')
        worker._handle(observation)
        screenshot = transport.completions[observation['task_uuid']]['result']['screenshot']
        assert Path(screenshot['path']).read_bytes().startswith(b'\x89PNG')
        assert transport.images[observation['task_uuid']] == Path(screenshot['path']).read_bytes()
        assert screenshot['delivery'] == 'wordpress_artifact'

        assert browser.act(sid, 'screenshot', {'timeout_ms': 2000})['bytes'] > 0
        first = browser.act(sid, 'dom_snapshot', {'max_chars': 40})
        second = browser.act(sid, 'dom_snapshot', {**first['next_arguments'], 'max_chars': 1000})
        assert first['truncated'] and first['next_offset'] == 40 and second['next_offset'] is None
        assert len(first['html'] + second['html']) == first['total_chars']
        browser._call(lambda: browser._pages[sid].evaluate("document.querySelector('h1').textContent='Playwright edited'"))
        assert browser.act(sid, 'dom_snapshot', first['next_arguments'])['error'] == 'snapshot_changed'
        assert browser.act(sid, 'dom_snapshot', {'offset': 40})['error'] == 'snapshot_fingerprint_required'

        redirected = task('navigate', session_id=sid, url='https://fixture.invalid/redirect')
        worker._handle(redirected)
        assert transport.failures[redirected['task_uuid']]['readback_required'] is True
        assert transport.failures[redirected['task_uuid']]['do_not_replay'] is True
        return_to_fixture = task('navigate', session_id=sid, url='https://fixture.invalid/')
        worker._handle(return_to_fixture)
        assert transport.completions[return_to_fixture['task_uuid']]['receipt']['verified'] is True

        click = task('click', session_id=sid, role='button', name='Change')
        worker._handle(click)
        assert transport.failures[click['task_uuid']]['do_not_replay'] is True
        after_click = task('observe', session_id=sid, selector='h1')
        worker._handle(after_click)
        assert transport.completions[after_click['task_uuid']]['result']['text'] == 'Changed'

        browser.act(sid, 'set_content', {'html': '''<button>Search products</button>
          <button oncontextmenu="event.preventDefault(); document.title = 'Context seen'"
                  onclick="document.title = String(event.detail)">Search</button>'''})
        target = {'role': 'button', 'name': 'Search', 'exact': True, 'timeout_ms': 2000}
        first_control = browser.act(sid, 'locator_snapshot', {'maxItems': 1, 'timeout_ms': 2000})
        assert first_control['count'] == 2 and first_control['truncated'] and first_control['next_offset'] == 1
        second_control = browser.act(sid, 'locator_snapshot', {'maxItems': 1, 'offset': first_control['next_offset']})
        assert second_control['items'][0]['text'] == 'Search' and second_control['next_offset'] is None
        browser.act(sid, 'click', {**target, 'button': 'right'})
        assert browser.act(sid, 'content')['title'] == 'Context seen'
        browser.act(sid, 'click', {**target, 'click_count': 3})
        assert browser.act(sid, 'content')['title'] == '3'

        # Actual Chromium inputs, independent DOM readback, and negative owner checks.
        browser.act(sid, 'set_content', {'html': """<input id="field"><button id="apply" onclick="document.querySelector('#out').textContent='clicked'">Apply</button><output id="out">initial</output><script>document.querySelector('#field').addEventListener('keydown',e=>{if(e.key==='Enter')document.querySelector('#out').textContent='submitted:'+e.target.value})</script>"""})
        def expect_input(action, **arguments):
            original = task(action, session_id=sid, **arguments)
            worker._handle(original)
            assert original['task_uuid'] not in transport.failures, transport.failures
            proof = transport.completions[original['task_uuid']]
            assert proof['receipt']['verified'] is True
            return original
        value = 'fixture text'
        filled = expect_input('fill', selector='#field', value=value)
        assert browser._call(lambda: browser._pages[sid].locator('#field').input_value()) == value
        clicked = expect_input('click', selector='#apply', postcondition={'selector':'#out','text':'clicked'})
        assert browser._call(lambda: browser._pages[sid].locator('#out').inner_text()) == 'clicked'
        pressed = expect_input('press', selector='#field', key='Enter', postcondition={'selector':'#out','text':'submitted:'+value})
        assert browser._call(lambda: browser._pages[sid].locator('#out').inner_text()) == 'submitted:'+value
        foreign = task('fill', session_id=sid, selector='#field', value='foreign', _prstudio_owner_hash='b'*64)
        worker._handle(foreign)
        assert foreign['task_uuid'] in transport.failures and foreign['task_uuid'] not in transport.completions
        assert browser._call(lambda: browser._pages[sid].locator('#field').input_value()) == value
        noop = task('press', session_id=sid, selector='#field', key='Enter', postcondition={'selector':'#out','text':'submitted:'+value})
        worker._handle(noop)
        assert noop['task_uuid'] in transport.failures and noop['task_uuid'] not in transport.completions
        assert transport.failures[noop['task_uuid']]['do_not_replay'] is True

        close = task('close', session_id=sid)
        worker._handle(close)
        assert transport.completions[close['task_uuid']]['receipt']['readback']['present'] is False
        assert not browser._standalone_owners
        source = root / 'sample.txt'
        source.write_bytes(b'Independent readback')
        steps = [{'opcode':'local.fs.hash','arguments':{'path':str(source)}}]
        manifest = {'id':'read-fixture','version':'1','steps':steps}
        skill = {**manifest, 'id':'skill-fixture','capability_requirements':['local.fs.hash'],
                 'success_criteria':['matching hash'],'failure_criteria':['missing hash'],'validation':{}}
        registry_tasks = []

        def registry_task(action, **arguments):
            original = {**task('launch', **arguments), 'action':action}
            worker._handle(original)
            assert original['task_uuid'] not in transport.failures, transport.failures
            registry_tasks.append(original)
            return transport.completions[original['task_uuid']]['result']

        registry_task('skill.register', manifest=skill)
        registry_task('workflow.register', manifest=manifest)
        plan = registry_task('workflow.plan', workflow_id=manifest['id'])
        identity = {'workflow_id':manifest['id'],'objective_id':plan['objective_id']}
        result = registry_task('workflow.execute', **identity)
        assert result['results'][0]['steps'][0]['digest'] == hashlib.sha256(source.read_bytes()).hexdigest()
        assert registry_task('workflow.resume', **identity) == result
        assert registry_task('workflow.delete', workflow_id=manifest['id'])['deleted'] == 1
        assert registry_task('skill.delete', skill_id=skill['id'])['deleted'] == 1
        assert registry_task('skill.delete', skill_id=skill['id'])['deleted'] == 0
        # Execute a two-step mutating workflow with separately specified file hash oracles.
        target = root / 'workflow-effect.txt'
        expected = hashlib.sha256(b'created!').hexdigest()
        created = hashlib.sha256(b'created').hexdigest()
        def verify_bytes(digest):
            return {'opcode':'local.fs.hash','arguments':{'path':str(target)},'expect':{'digest':digest}}
        mutation = {'id':'mutation-fixture','version':'1','steps':[
            {'opcode':'local.fs.write','arguments':{'path':str(target),'data':'created'},'verification':verify_bytes(created)},
            {'opcode':'local.fs.append','arguments':{'path':str(target),'data':'!'},'verification':verify_bytes(expected)}]}
        registry_task('workflow.register', manifest=mutation)
        plan = registry_task('workflow.plan', workflow_id=mutation['id'])
        identity = {'workflow_id':mutation['id'],'objective_id':plan['objective_id']}
        result = registry_task('workflow.execute', **identity)
        assert target.read_bytes() == b'created!'
        assert registry_task('workflow.resume', **identity) == result
        assert target.read_bytes() == b'created!'
        assert registry_task('workflow.delete', workflow_id=mutation['id'])['deleted'] == 1
        for original in (launch, navigation, observation, filled, clicked, pressed, close, *registry_tasks):
            reply = transport.completions[original['task_uuid']]
            print(json.dumps({'task': original, 'result': reply['result'], 'receipt': reply['receipt']}))
    finally:
        browser.shutdown()
        db.close_all()
