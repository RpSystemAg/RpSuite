"""Run the suite's source checks and isolated contract regressions."""
import ast
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
import os
import subprocess
import sys
from tempfile import TemporaryDirectory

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
    python_files = sorted(path for name in ('apps', 'tests', 'tools') for path in (ROOT / name).rglob('*.py'))
    for path in python_files:
        ast.parse(path.read_bytes(), filename=str(path))
    php_files = sorted(WP.rglob('*.php'))
    with ThreadPoolExecutor(max_workers=4) as pool:
        list(pool.map(php_lint, php_files))
    print(f'Validated syntax of {len(python_files)} Python and {len(php_files)} PHP files', flush=True)
    run(PHP, '-n', INTEGRATION / 'test-file-audit-state.php')
    state = os.environ.get('RPSUITE_QA_STATE')
    report = os.environ.get('RPSUITE_QA_REPORT')
    report_args = ['--report', report] if report else []
    if state:
        run(sys.executable, '-B', ROOT / 'tools/qa_runner.py', '--state', state, '--workers', '4', *report_args)
    else:
        with TemporaryDirectory(prefix='rpsuite-source-qa-') as temporary:
            run(sys.executable, '-B', ROOT / 'tools/qa_runner.py', '--state', temporary, '--workers', '4', *report_args)


if __name__ == '__main__':
    main()
