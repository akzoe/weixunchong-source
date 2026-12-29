#!/usr/bin/env python3
from __future__ import annotations

import argparse
import os
import sys
import time


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--pid-file", required=True)
    parser.add_argument("--log-file", required=True)
    parser.add_argument("command", nargs=argparse.REMAINDER)
    args = parser.parse_args()
    command = args.command[1:] if args.command[:1] == ["--"] else args.command
    if not command:
        print("daemonize.py: missing command", file=sys.stderr)
        return 64

    pid_file = args.pid_file
    log_file = args.log_file
    os.makedirs(os.path.dirname(os.path.abspath(pid_file)) or ".", exist_ok=True)
    os.makedirs(os.path.dirname(os.path.abspath(log_file)) or ".", exist_ok=True)

    first = os.fork()
    if first > 0:
        os.waitpid(first, 0)
        for _ in range(50):
            if os.path.isfile(pid_file):
                with open(pid_file, encoding="utf-8") as fh:
                    printed = fh.read().strip()
                if printed.isdigit() and _pid_alive(int(printed)):
                    print(printed)
                    return 0
            time.sleep(0.05)
        print("daemonize.py: child did not write a live pid file", file=sys.stderr)
        return 1

    os.setsid()
    second = os.fork()
    if second > 0:
        os._exit(0)

    os.chdir("/")
    fd = os.open(log_file, os.O_WRONLY | os.O_CREAT | os.O_APPEND, 0o644)
    os.dup2(fd, 1)
    os.dup2(fd, 2)
    os.close(fd)
    devnull = os.open("/dev/null", os.O_RDONLY)
    os.dup2(devnull, 0)
    os.close(devnull)
    with open(pid_file, "w", encoding="utf-8") as fh:
        fh.write(str(os.getpid()))
    os.execvpe(command[0], command, os.environ)


def _pid_alive(pid: int) -> bool:
    try:
        os.kill(pid, 0)
    except OSError:
        return False
    return True


if __name__ == "__main__":
    sys.exit(main())
