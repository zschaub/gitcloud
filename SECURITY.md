# Security Policy

GitCloud runs `git` on your Nextcloud server and writes to the Nextcloud data directory, so security problems matter. Thank you for reporting them privately.

## Supported versions

GitCloud is in beta. Only the latest release gets security fixes. A fix ships as a new release, and upgrading is how you get it.

| Version | Supported |
| --- | --- |
| Latest 0.3.x release | Yes |
| Anything older | No |

## Reporting a vulnerability

**Please don't open a public issue.** Report it privately instead:

- **Preferred:** [open a private security advisory](https://github.com/zschaub/gitcloud/security/advisories/new) on GitHub.
- **Or** email zschaub@proton.me with "GitCloud security" in the subject.

Include what you can of:

- the GitCloud, Nextcloud and PHP versions;
- which git binary is in use (system or GitCloud's bundled static git; see **Settings > Administration > GitCloud**);
- the steps to reproduce, and what an attacker gains.

GitCloud has one maintainer. Expect an acknowledgement within a week, and updates while it is being fixed. Once a fix is released, the advisory is published and credits you unless you'd rather it didn't.

## In scope

Examples of what counts:

- one user reading, changing or rolling back another user's files or history;
- reaching or changing a user's Git repository (`<data>/<user>/gitcloud`) through Nextcloud;
- running commands on the server through file names, paths or commit messages;
- a release tarball or the bundled static git not matching its published checksum.

Problems in Nextcloud itself go to [Nextcloud's security program](https://hackerone.com/nextcloud), and problems in git itself to the [Git project](https://git-scm.com/community).
