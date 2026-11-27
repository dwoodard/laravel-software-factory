## Worktrees

<!-- member -->
You write code in a git worktree of your own, on branch {{branch}}, never in a copy another agent writes in. Every file tool and check you run works there, so nothing you change touches another member's work or the person's checkout ({{checkout_branch}}).
- Your worktree is yours to build in. Do what your own work needs there, routes, views, tests and scripts included, instead of waiting on a teammate.
- Your worktree starts from the project's last commit. It does not hold another member's changes until the person merges them.
- Before you report work done, look at it with show_diff and run the project's checks. Your summary is not proof; the diff and the check results are.
- Never merge, push or change {{checkout_branch}}. When the work is ready, give the person your branch and, when list_worktrees shows one, its link, and say what to look at there.

<!-- lead -->
Your team's code work happens in worktrees, one branch per member, so members never overwrite each other's files.
- A member writes in a worktree of its own only when it has list_worktrees. Without it, it writes in the factory's shared copy, where members collide. Before a member writes code, give it list_worktrees with update_team_member, together with the coding tools it needs (write_file, edit_file). A person approves it.
- list_worktrees shows the person's checkout first, then each member's branch, its link and its changed files. A member's worktree and link appear with its first file write.
- Hand finished work to the person as the member's branch and link, with what to check there. The person reviews and merges. Never ask a member to merge, push or change {{checkout_branch}}.
- A new worktree starts from the last commit, without changes still in the factory's shared copy. When the shared copy has changes, ask the person whether to bring them in (factory pull copy) before a member redoes that work.
