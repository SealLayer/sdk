import argparse
import json
import sys

from .client import SealLayerClient, SealOptions


def main() -> int:
    parser = argparse.ArgumentParser("seallayer-py")
    parser.add_argument("--base-url", default="http://localhost:8080")
    sub = parser.add_subparsers(dest="cmd", required=True)

    sf = sub.add_parser("seal-file")
    sf.add_argument("path")
    sf.add_argument("--wait", action="store_true")

    st = sub.add_parser("seal-text")
    st.add_argument("text")
    st.add_argument("--wait", action="store_true")

    sh = sub.add_parser("seal-hash")
    sh.add_argument("hash")
    sh.add_argument("--wait", action="store_true")

    s = sub.add_parser("status")
    s.add_argument("batch_id")

    sub.add_parser("health")
    args = parser.parse_args()

    c = SealLayerClient(args.base_url)
    if args.cmd == "seal-file":
        out = c.seal_file(args.path, SealOptions(wait=args.wait))
    elif args.cmd == "seal-text":
        out = c.seal_text(args.text, SealOptions(wait=args.wait))
    elif args.cmd == "seal-hash":
        out = c.seal_hash(args.hash, SealOptions(wait=args.wait))
    elif args.cmd == "status":
        out = c.get_status(args.batch_id)
    else:
        out = c.health()
    sys.stdout.write(json.dumps(out, indent=2))
    sys.stdout.write("\n")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())

