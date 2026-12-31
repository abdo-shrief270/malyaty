#!/usr/bin/env python3
"""The gate in front of a release (part 7 of the proposal). Runs in the release workflow, before anything is built.

  gate.py release <version>   may this commit become that version?
  gate.py settings            may this commit's settings go to a server? Only the newest commit of main
  gate.py button              only: did the owner press it, on main?

It stops when: somebody else than the repository's owner started the run (or started it again), a button was pressed on
another branch than main, the version has not the form v1.2.3 or is older than another one, the commit is not on main,
or its checks are not green. The job that holds a server's key asks again: GitHub can run one job of an old run once
more, without the jobs before it.
It reads GitHub's own records with the workflow's token (it needs: actions read, contents read) and changes nothing.
"""
import json
import os
import re
import sys
import urllib.error
import urllib.request

VERSION = re.compile(r"^v([0-9]{1,4})\.([0-9]{1,4})\.([0-9]{1,4})\Z")


def stop(message):
    print("::error::" + message)
    sys.exit(1)


def numbers(version):
    found = VERSION.match(version)
    return tuple(int(n) for n in found.groups()) if found else None


def who(owner, *people):
    """None when all of them are the owner, or what is wrong."""
    if not owner or any((p or "").lower() != owner.lower() for p in people):
        return "only the repository's owner starts this"
    return None


def version_problem(version, commit, tags):
    """tags: {name: commit}. None when the version may be used for this commit."""
    mine = numbers(version)
    if mine is None:
        return "a version looks like v1.2.3"
    if tags.get(version, commit) != commit:
        return "%s exists already, on another commit" % version
    # Its own tag does not count: a version that is published on GitHub has its tag before this gate is asked.
    known = sorted((n, t) for n, t in ((numbers(t), t) for t in tags) if n and t != version)
    if known and mine < known[-1][0]:
        return "%s is older than %s, which exists already" % (version, known[-1][1])
    return None


def checks_problem(runs, this_workflow):
    """runs: GitHub's records of the workflows that ran on this commit. The newest run of each workflow counts, and the
    release workflow itself does not."""
    newest = {}
    for run in runs:
        path = run["path"].split("@")[0]
        if path == this_workflow or run["event"] not in ("push", "workflow_dispatch", "schedule", "merge_group"):
            continue
        if path not in newest or (run["run_number"], run["run_attempt"]) > (newest[path]["run_number"], newest[path]["run_attempt"]):
            newest[path] = run
    if not any(run["conclusion"] == "success" for run in newest.values()):
        return "no check of this commit is green yet: a release needs a green main"
    bad = sorted(path for path, run in newest.items() if run["conclusion"] not in ("success", "skipped", "neutral"))
    return "these checks of this commit are not green: " + ", ".join(bad) if bad else None


def ask(path):
    request = urllib.request.Request(os.environ.get("GITHUB_API_URL", "https://api.github.com") + path, headers={
        "Authorization": "Bearer " + os.environ["GH_TOKEN"], "Accept": "application/vnd.github+json"})
    try:
        with urllib.request.urlopen(request, timeout=30) as answer:
            return json.load(answer)
    except urllib.error.HTTPError as error:
        stop("GitHub answered %d to %s" % (error.code, path.split("?")[0]))


def pages(path, key=None):
    out, page = [], 1
    while page <= 20:
        got = ask("%s%sper_page=100&page=%d" % (path, "&" if "?" in path else "?", page))
        got = got[key] if key else got
        out += got
        if len(got) < 100:
            break
        page += 1
    return out


def main():
    env = os.environ
    wrong = who(env.get("GITHUB_REPOSITORY_OWNER"), env.get("GITHUB_ACTOR"), env.get("GITHUB_TRIGGERING_ACTOR"))
    if wrong:
        stop(wrong)
    if env.get("GITHUB_EVENT_NAME") != "release" and env.get("GITHUB_REF") != "refs/heads/main":
        stop("this button is pressed on the branch main only")
    commit, repository = env["GITHUB_SHA"], "/repos/" + env["GITHUB_REPOSITORY"]
    if sys.argv[1:] == ["button"]:
        print("started by the owner, on main")
        return
    if sys.argv[1:] == ["settings"]:
        if ask(repository + "/commits/main")["sha"] != commit:
            stop("main has moved on since: old settings are not put back. Press the button again")
        print("these are the newest settings of main")
        return
    if len(sys.argv) != 3 or sys.argv[1] != "release":
        print(__doc__)
        sys.exit(2)
    version = sys.argv[2]
    if numbers(version) is None:
        stop("a version looks like v1.2.3")
    if ask("%s/compare/main...%s" % (repository, commit))["status"] not in ("identical", "behind"):
        stop("this commit is not on main")
    tags = {t["name"]: t["commit"]["sha"] for t in pages(repository + "/tags")}
    this_workflow = env["GITHUB_WORKFLOW_REF"].split("@")[0].split("/", 2)[2]
    for wrong in (version_problem(version, commit, tags),
                  checks_problem(pages("%s/actions/runs?head_sha=%s" % (repository, commit), "workflow_runs"), this_workflow)):
        if wrong:
            stop(wrong)
    print("%s may be made from commit %s: it is on main, and its checks are green" % (version, commit[:12]))


if __name__ == "__main__":
    main()
