"""Configure coverage.py only in a disposable hosted Python environment."""
from pathlib import Path
import os,site,sys
def main():
    if os.environ.get('GITHUB_ACTIONS')!='true':raise RuntimeError('hosted only')
    raw=Path(os.environ['RUNNER_TEMP'])/'full-coverage-raw'
    raw.mkdir(exist_ok=False)
    config=raw/'coverage.ini'
    config.write_text('[run]\nbranch = True\nparallel = True\nrelative_files = True\nsource =\n    apps/windows/agent\n    apps/windows/install\n    tools\n',encoding='utf-8')
    p=Path(site.getsitepackages()[0])/'rpsuite_qa_coverage.pth'
    with p.open('x',encoding='utf-8') as f:f.write('import coverage; coverage.process_startup()\n')
    with open(os.environ['GITHUB_ENV'],'a',encoding='utf-8') as f:
        f.write('COVERAGE_PROCESS_START='+str(config)+'\nCOVERAGE_FILE='+str(raw/'.coverage')+'\nRPSUITE_LCOV_DIR='+str(raw)+'\n')
if __name__=='__main__':main()
