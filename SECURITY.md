# Security policy

## Supported versions

| Version                                     | Security fixes                                       | Supported until                             |
| ------------------------------------------- | ---------------------------------------------------- | ------------------------------------------- |
| `1.x` (first stable line, not yet released) | Yes, as a patch release                              | 6 months after the next major version ships |
| Latest pre-release                          | Fixed in the next pre-release (not a supported line) | none                                        |
| Older versions, `develop`                   | No: upgrade to the latest release                    | ended                                       |

One major line supports several Laravel versions for as long as that is easy: today Laravel 12 and 13. Laravel 14 is added in a minor release when it ships. When keeping the oldest Laravel version becomes a burden, a new major version requires a newer one. There are never two full lines.

The current major version gets every fix. When the next one ships, the previous major version gets security fixes only, for 6 months and never past the end of [security support](https://laravel.com/docs/releases#support-policy) of the newest Laravel version it supports. The table then gives that end as a calendar date, which is never moved to an earlier day.

## Reporting a vulnerability

Please do not open a public issue. Report suspected vulnerabilities through private vulnerability reporting on GitHub or by emailing security@qiick.io. We aim to acknowledge reports within five business days and agree a disclosure date with you.

Include the affected version or commit, the impact and a minimal reproduction with dummy data. Keep production credentials and personal data out of reports.

## Security updates

A fix ships free of charge as a separate security release: a patch on every supported line, never bundled with new features, with a `Security` entry in the CHANGELOG. Every fix is published in a GitHub security advisory with a CVE ID, so the GitHub Advisory Database, Dependabot and `composer audit` tell operators. Watch this repository's releases and security advisories to hear of a fix the day it ships.

## Critical issues

Reading, writing, replaying or approving tools in another owner's or another organisation's conversation, export or erasure that reaches the wrong subject or organisation, and provider secrets written to stored messages or logs are critical.

## Release integrity

Release tags are signed by the maintainer and show as **Verified** on GitHub; a release whose tag is not Verified is not ours.
