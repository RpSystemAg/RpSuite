"""Build the exact-source inventory without executing catalog examples."""
import argparse
import json
from pathlib import Path
import qa_inventory
import qa_runner

ROOT=qa_runner.ROOT


def main():
    parser=argparse.ArgumentParser(description=__doc__)
    sub=parser.add_subparsers(dest="action",required=True)
    inv=sub.add_parser("inventory")
    inv.add_argument("--database",required=True,type=Path)
    args=parser.parse_args()
    print(json.dumps(qa_inventory.create(ROOT,args.database),sort_keys=True))
    return 0


if __name__=="__main__":
    raise SystemExit(main())
