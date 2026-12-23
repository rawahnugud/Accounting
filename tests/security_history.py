"""Conservative history checks; never print matches or credential values."""
import re
import subprocess

def git(*args):
    return subprocess.check_output(["git", *args], text=True)

paths = set(git("log", "--all", "--format=", "--name-only", "--diff-filter=AMR").splitlines())
sensitive = re.compile(r"(?:^|/)(?:\.env(?:\..*)?|auth\.json)$|\.(?:pem|key|sqlite(?:3)?(?:-wal|-shm)?|sql\.gz|sqlite\.gz\.enc)$", re.I)
suspect = sorted(p for p in paths if sensitive.search(p) and not p.endswith("/.env.example") and p != ".env.example")
pattern = r"gh[pousr]_[A-Za-z0-9]{30,}|github_pat_[A-Za-z0-9_]{40,}|AKIA[A-Z0-9]{16}|sk_live_[A-Za-z0-9]{16,}|-----BEGIN (RSA |EC |OPENSSH |DSA |ENCRYPTED )?PRIVATE KEY-----"
commits = git("log", "--all", "--format=%H", "-G", pattern, "--", ".", ":(exclude)tests/security_history.py").splitlines()
assert not suspect and not commits, f"Review history: {len(suspect)} sensitive-path candidates, {len(commits)} credential-pattern commits (values withheld)."
print("PASS targeted Git history scan (not exhaustive)")
