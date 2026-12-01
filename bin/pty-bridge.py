#!/usr/bin/env python3
"""
atannex/terminal: runs a program on a real pseudo-terminal and bridges it to
this process's stdin/stdout, for the session worker (bin/terminal-worker),
which can't open a PTY from PHP.

    pty-bridge.py ROWS COLS SIZE_FILE [--limit NAME=VALUE ...] -- program [args...]

Limits (applied to the program and everything it starts, before it runs):
AS (bytes of memory), CPU (seconds), NPROC (processes for the user), FSIZE
(bytes per file).

SIGUSR1: read "ROWS COLS" from SIZE_FILE and resize the terminal (the
kernel tells the program with SIGWINCH). SIGTERM/SIGHUP, or the worker
going away (end of stdin): hang up the program's whole process group and
leave. Exits with the program's status.
"""

import errno
import fcntl
import os
import pty
import resource
import select
import signal
import struct
import sys
import termios
import time

LIMITS = {
    "AS": resource.RLIMIT_AS,
    "CPU": resource.RLIMIT_CPU,
    "NPROC": getattr(resource, "RLIMIT_NPROC", None),
    "FSIZE": resource.RLIMIT_FSIZE,
}


def parse(argv):
    if len(argv) < 6:
        raise ValueError("too few arguments")

    rows, cols, size_file = int(argv[1]), int(argv[2]), argv[3]
    if not (1 <= rows <= 1000 and 1 <= cols <= 1000):
        raise ValueError("bad size")

    limits, rest = [], argv[4:]
    while rest and rest[0] == "--limit":
        name, _, value = rest[1].partition("=")
        if name not in LIMITS or LIMITS[name] is None or not value.isdigit():
            raise ValueError("bad limit: " + rest[1])
        limits.append((LIMITS[name], int(value)))
        rest = rest[2:]

    if not rest or rest[0] != "--" or len(rest) < 2:
        raise ValueError("expected -- program")

    return rows, cols, size_file, limits, rest[1:]


def close_inherited():
    """Closes every descriptor above stderr: whatever started us (a web request) may have left its sockets open."""
    for directory in ("/proc/self/fd", "/dev/fd"):
        try:
            fds = [int(name) for name in os.listdir(directory) if name.isdigit()]
        except OSError:
            continue
        for fd in fds:
            if fd > 2:
                try:
                    os.close(fd)
                except OSError:
                    pass
        return


def main():
    close_inherited()

    try:
        rows, cols, size_file, limits, program = parse(sys.argv)
    except (ValueError, IndexError) as error:
        sys.stderr.write("usage: pty-bridge.py ROWS COLS SIZE_FILE [--limit NAME=VALUE ...] -- program [args...] (%s)\n" % error)
        return 2

    pid, master = pty.fork()
    if pid == 0:
        try:
            for limit, value in limits:
                resource.setrlimit(limit, (value, value))
            os.execvp(program[0], program)
        except (OSError, ValueError) as error:
            os.write(2, ("%s: %s\r\n" % (program[0], getattr(error, "strerror", None) or error)).encode())
        os._exit(127)

    def resize(r, c):
        try:
            fcntl.ioctl(master, termios.TIOCSWINSZ, struct.pack("HHHH", r, c, 0, 0))
        except OSError:
            pass

    def on_resize(*_):
        try:
            with open(size_file) as handle:
                r, c = handle.read().split()[:2]
            r, c = int(r), int(c)
            if 1 <= r <= 1000 and 1 <= c <= 1000:
                resize(r, c)
        except (OSError, ValueError):
            pass

    def hang_up(*_):
        # The child leads its own session (pty.fork), so its process group is its pid.
        for sig in (signal.SIGHUP, signal.SIGTERM, signal.SIGKILL):
            try:
                os.killpg(pid, sig)
            except OSError:
                break
            for _ in range(10):
                if os.waitpid(pid, os.WNOHANG)[0]:
                    os._exit(129)
                time.sleep(0.05)
        os._exit(129)

    resize(rows, cols)
    signal.signal(signal.SIGUSR1, on_resize)
    signal.signal(signal.SIGTERM, hang_up)
    signal.signal(signal.SIGHUP, hang_up)

    stdin, stdout = sys.stdin.fileno(), sys.stdout.fileno()

    while True:
        try:
            ready, _, _ = select.select([master, stdin], [], [])
        except InterruptedError:
            continue

        if master in ready:
            try:
                data = os.read(master, 65536)
            except OSError as error:
                if error.errno == errno.EIO:  # the program closed the terminal: it has ended
                    break
                raise
            if not data:
                break
            while data:
                data = data[os.write(stdout, data):]

        if stdin in ready:
            data = os.read(stdin, 65536)
            if not data:
                hang_up()  # the worker went away: nothing would read the output
            while data:
                data = data[os.write(master, data):]

    _, status = os.waitpid(pid, 0)
    if os.WIFEXITED(status):
        return os.WEXITSTATUS(status)
    return 128 + os.WTERMSIG(status) if os.WIFSIGNALED(status) else 1


if __name__ == "__main__":
    sys.exit(main())
