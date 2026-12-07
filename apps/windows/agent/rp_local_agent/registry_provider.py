from __future__ import annotations
import json, uuid
from .util import json_dumps, utc_ts

PROCEDURE_ACTIONS = frozenset(('skill.register', 'workflow.register', 'workflow.execute', 'workflow.resume'))
REGISTRY_EFFECT_ACTIONS = PROCEDURE_ACTIONS | {'skill.delete', 'workflow.delete', 'workflow.plan'}

class RegistryValidationError(ValueError): pass

class SkillWorkflowRegistry:
    def __init__(self, db): self.db=db
    def _validate(self, kind, manifest):
        if not isinstance(manifest,dict): raise RegistryValidationError('manifest_must_be_object')
        ident=str(manifest.get(f'{kind}_id') or manifest.get('id') or '').strip()
        version=str(manifest.get('version') or '').strip()
        if not ident or not version: raise RegistryValidationError(f'{kind}_id_and_version_required')
        if kind=='skill':
            required=['capability_requirements','steps','success_criteria','failure_criteria','validation']
            missing=[x for x in required if x not in manifest]
            if missing: raise RegistryValidationError('skill_manifest_missing:'+','.join(missing))
        elif kind=='workflow':
            if not isinstance(manifest.get('steps'),list) or not manifest['steps']: raise RegistryValidationError('workflow_steps_required')
        return ident,version
    def register_skill(self,manifest): return self._register('skill',manifest)
    def register_workflow(self,manifest): return self._register('workflow',manifest)
    def _register(self,kind,manifest):
        ident,version=self._validate(kind,manifest); now=utc_ts(); table='skills' if kind=='skill' else 'workflows'; col=f'{kind}_id'
        self.db.connect().execute(f'''INSERT INTO {table}({col},version,manifest,created_at,updated_at) VALUES(?,?,?,?,?)
          ON CONFLICT({col}) DO UPDATE SET version=excluded.version,manifest=excluded.manifest,updated_at=excluded.updated_at''',(ident,version,json_dumps(manifest),now,now))
        return {'ok':True,f'{kind}_id':ident,'version':version}
    def get(self,kind,ident):
        table='skills' if kind=='skill' else 'workflows'; col=f'{kind}_id'; r=self.db.connect().execute(f'SELECT * FROM {table} WHERE {col}=?',(ident,)).fetchone()
        if not r:return None
        d=dict(r);d['manifest']=json.loads(d['manifest']);return d
    def list(self,kind):
        table='skills' if kind=='skill' else 'workflows'; col=f'{kind}_id'; rows=self.db.connect().execute(f'SELECT {col},version,created_at,updated_at FROM {table} ORDER BY {col}').fetchall();return [dict(r) for r in rows]
    def delete(self,kind,ident):
        table='skills' if kind=='skill' else 'workflows'; col=f'{kind}_id'; cur=self.db.connect().execute(f'DELETE FROM {table} WHERE {col}=?',(ident,));return {'ok':True,'deleted':cur.rowcount}

    def effect_readback(self, action, args, result):
        if not isinstance(result, dict) or result.get('ok') is not True or action not in REGISTRY_EFFECT_ACTIONS:
            return None
        kind, operation = action.split('.')
        identifier = result.get(f'{kind}_id')
        if operation == 'delete':
            identifier = args[f'{kind}_id']
            deleted = result.get('deleted')
            if (not identifier or type(deleted) is not int or deleted not in (0, 1)
                    or self.get(kind, identifier) is not None):
                return None
            return {'method': 'local_registry_readback', 'action': action, 'id': identifier,
                    'deleted': deleted, 'present': False}
        if operation == 'register':
            saved = self.get(kind, identifier)
            if not saved or saved['manifest'] != args['manifest'] or saved['version'] != result.get('version'):
                return None
            return {'method': 'local_registry_readback', 'action': action, 'id': identifier, 'version': saved['version']}
        objective = result.get('objective_id')
        if (not objective or identifier != args['workflow_id']
                or (args.get('objective_id') and objective != args['objective_id'])):
            return None
        rows = self.list_subtasks(objective)
        if not rows or any(row['workflow_id'] != identifier for row in rows):
            return None
        if operation == 'plan':
            subtasks = [row['subtask_id'] for row in rows]
            if (subtasks != result.get('subtasks') or len(subtasks) != result.get('count')
                    or any(row['arguments'].get('workflow_arguments') != (args.get('arguments') or {}) for row in rows)):
                return None
            return {'method': 'local_workflow_plan_readback', 'workflow_id': identifier,
                    'objective_id': objective, 'subtasks': subtasks}
        if (any(row['status'] != 'completed' for row in rows)
                or [row['result'] for row in rows] != result.get('results')):
            return None
        return {'method': 'local_registry_readback', 'action': action, 'id': identifier,
                'objective_id': objective, 'completed_steps': len(rows)}

    def plan_workflow(self,objective_id,workflow_id,arguments=None):
        wf=self.get('workflow',workflow_id)
        if not wf: raise KeyError('workflow_not_found')
        now=utc_ts(); created=[]
        with self.db.tx() as c:
            old_rows=c.execute('SELECT subtask_id,workflow_id,step_index,arguments FROM subtasks WHERE objective_id=? ORDER BY step_index,created_at',(objective_id,)).fetchall()
            if old_rows:
                if len(old_rows)!=len(wf['manifest']['steps']):
                    raise RegistryValidationError('workflow_reentry_existing_subtasks_count_mismatch')
                for i,row in enumerate(old_rows):
                    prior=json.loads(row['arguments'] or '{}')
                    if (row['workflow_id']!=workflow_id or row['step_index']!=i
                        or prior.get('workflow_arguments',{})!=(arguments or {})
                        or prior.get('step')!=wf['manifest']['steps'][i]):
                        raise RegistryValidationError('workflow_reentry_existing_subtasks_conflict')
                return {'ok':True,'objective_id':objective_id,'workflow_id':workflow_id,
                        'subtasks':[r['subtask_id'] for r in old_rows],
                        'count':len(old_rows),'deduplicated':True}
            for i,step in enumerate(wf['manifest']['steps']):
                sid=str(uuid.uuid4()); skill_id=step.get('skill_id') if isinstance(step,dict) else None; skill_version=None; skill_manifest=None
                if skill_id:
                    sk=self.get('skill',skill_id)
                    if not sk: raise KeyError('skill_not_found:'+str(skill_id))
                    skill_version=sk['version']; skill_manifest=json_dumps(sk['manifest'])
                c.execute('INSERT INTO subtasks(subtask_id,objective_id,skill_id,workflow_id,step_index,skill_version,skill_manifest,status,arguments,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)',(sid,objective_id,skill_id,workflow_id,i,skill_version,skill_manifest,'planned',json_dumps({'workflow_arguments':arguments or {},'step':step}),now,now));created.append(sid)
        return {'ok':True,'objective_id':objective_id,'workflow_id':workflow_id,'subtasks':created,'count':len(created)}
    def list_subtasks(self,objective_id):
        rows=self.db.connect().execute('SELECT * FROM subtasks WHERE objective_id=? ORDER BY step_index,created_at',(objective_id,)).fetchall();out=[]
        for r in rows:
            d=dict(r)
            for k in ('arguments','result','error','skill_manifest'):
                if d.get(k):
                    try:d[k]=json.loads(d[k])
                    except Exception:pass
            out.append(d)
        return out
