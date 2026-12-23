#!/usr/bin/env python3
import argparse
import os
import sys

from fnmatch import fnmatch


def main(env_pattern: str) -> int:
    org_secrets = {
        name: value
        for name, value in os.environ.items()
        # Secrets that are not defined in GitHub Actions are passed as empty strings.
        if fnmatch(name, env_pattern) and value
    }

    if not org_secrets:
        print(f"No environment variable matching {env_pattern}", file=sys.stderr)
        return 1

    with open(".env.local", "a") as f:
        for name, value in sorted(org_secrets.items()):
            f.write(f'{name}="{value}"\n')

    return 0


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument(
        "env_pattern",
        help="Glob pattern for environment variables to add to .env.local",
    )
    args = parser.parse_args()

    sys.exit(main(env_pattern=args.env_pattern))
