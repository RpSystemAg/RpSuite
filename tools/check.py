"""Run the suite's source checks and isolated contract regressions."""
import ast
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
import os
import subprocess
import sys
import unittest

ROOT = Path(__file__).resolve().parents[1]
WP = ROOT / 'apps/wordpress/rpsuite-unified-control'
INTEGRATION = ROOT / 'tests/integration'
PHP = os.environ.get('RPSUITE_PHP', 'php')


def run(*args):
    subprocess.run([str(item) for item in args], cwd=ROOT, check=True)


def php_lint(path):
    result = subprocess.run([PHP, '-n', '-l', str(path)], cwd=ROOT, capture_output=True, text=True)
    if result.returncode:
        raise RuntimeError(result.stdout + result.stderr)


def main():
    run(sys.executable, '-B', ROOT / 'tools/workflow_index.py')
    run(sys.executable, '-B', INTEGRATION / 'test-oauth-refresh.py')
    run(sys.executable, '-B', INTEGRATION / 'test_chatgpt_distribution.py')
    run(sys.executable, '-B', INTEGRATION / 'test_local_effect_wire.py', PHP, WP)
    python_files = sorted(path for name in ('apps', 'tests', 'tools') for path in (ROOT / name).rglob('*.py'))
    for path in python_files:
        ast.parse(path.read_bytes(), filename=str(path))
    php_files = sorted(WP.rglob('*.php'))
    with ThreadPoolExecutor(max_workers=4) as pool:
        list(pool.map(php_lint, php_files))
    print(f'Validated syntax of {len(python_files)} Python and {len(php_files)} PHP files', flush=True)
    for name, args in (
        ('test-admission.php', [WP]),
        ('test-core-maintenance.php', [WP]),
        ('test-playwright-route.php', [WP, WP]),
        ('test-browser-status-page.php', [WP]),
        ('test-gateway-continuity.php', [WP]),
        ('test-gateway-worker.php', [WP]),
        ('test-compound-routing.php', [WP]),
        ('test-frontend-native-idempotency.php', [WP]),
        ('test-capability-inventory.php', [WP]),
        ('test-workflow-catalog.php', [WP]),
        ('test-workflow-dry-run.php', [WP]),
        ('test-workflow-continuity.php', [WP]),
        ('test_term_meta.php', [WP]),
    ):
        run(PHP, '-n', INTEGRATION / name, *args)
    sys.path.insert(0, str(ROOT / 'apps/windows/agent'))
    sys.dont_write_bytecode = True
    local_tests = unittest.defaultTestLoader.discover(str(ROOT / 'tests/windows'))
    if not unittest.TextTestRunner(verbosity=2).run(local_tests).wasSuccessful():
        raise SystemExit(1)
    node_tests = sorted((ROOT / 'apps/chrome/tests').glob('*.test.mjs'))
    run('node', '--test', '--test-concurrency=3', '--test-reporter=dot', *node_tests)


if __name__ == '__main__':
    main()
