# Releasing Sneeze

> **Status: not in use yet.** No signed release is being made at the moment, so `ReleaseSignature::PUBLIC_KEY` is empty and the one-button updater refuses to install until it is set. Manual zip upload is unaffected. This page describes the intended process and will be revisited before the first signed release.
>
> **To revisit:** automate signing in a GitHub Actions release workflow (secret key stored as an Actions secret in an Environment with required approval; the workflow builds `sneeze-<tag>.zip`, signs it with `tools/release-sign.php` and uploads both assets). Key generation stays a one-time manual step.

The one-button updater (Settings → Update Sneeze → From GitHub) installs only zips signed with the maintainer's
Ed25519 release key. A changed `update_repo` setting or a hijacked repository cannot push code to sites without it.

## One-time setup
1. `php tools/release-keygen.php` prints a public and a secret key.
2. Put the public key in `ReleaseSignature::PUBLIC_KEY` (lib/ReleaseSignature.php) and commit it.
3. Keep the secret key offline (password manager). Never commit it, never put it on a server.

Until the public key is set, the updater refuses to install and says so. Uploading a zip by hand still works.

## Each release
1. Build the package zip (top folder `sneeze/` or the files at the root, containing `index.php` and `lib/`).
2. Name it `sneeze-<tag>.zip`, for example `sneeze-v2.1.0.zip`.
3. `SNEEZE_RELEASE_SECRET_KEY=<hex> php tools/release-sign.php sneeze-v2.1.0.zip` writes `sneeze-v2.1.0.zip.sig`.
4. Publish the GitHub release for the tag with both files attached as assets.

## Marketplace plugins
`registry.json` in Gaspware-dev/sneeze-plugins must pin every release it vouches for:

    {"plugins": [{"id": "wipe", "name": "Wipe", "description": "...", "repo": "owner/name",
                  "versions": {"1.2.0": "<sha256 of the release zip>"}}]}

Sneeze installs a plugin only when the registry lists the SHA-256 of that exact version's zip. Get it with
`curl -L https://api.github.com/repos/<owner>/<name>/zipball/v1.2.0 | sha256sum` after the tag exists. A legacy
`"sha256"` next to `"version"` is also read.
