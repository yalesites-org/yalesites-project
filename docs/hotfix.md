# Hotfix flow

A hotfix ships a fix from `master` without releasing whatever else is on `develop`. This
is the existing flow and needs no workflow change.

This page covers yalesites-project. A hotfix that also changes tokens,
component-library-twig or atomic releases those first, in that order: see the
[cross-repo hotfix runbook](https://github.com/yalesites-org/YaleSites-Internal/blob/main/docs/hotfix.md).

## Steps

1. Branch from `master`: `git fetch origin && git switch --no-track -c <issue>-<slug> origin/master`.
2. Make the fix with a `fix:` commit. A `fix:` produces a patch release. A `feat:` commit
   produces a minor release.
3. For an atomic release, update the `yalesites-org/atomic` pin in
   `web/profiles/custom/yalesites_profile/composer.json`. Change the root `composer.json`
   only when the fix has to be made there, as a core or security hotfix may require. Contrib
   modules still go in the profile's `composer.json`. Never commit `composer.lock`.
4. Open a pull request into `master`, with a title that starts with `Hotfix:`.
5. **Test it yourself before merging.** `.github/workflows/build_deploy_and_test.yml`
   skips pull requests into `master`, so no lint run or multidev build happens. Run
   `composer code-sniff` and check the change on a local site.
6. Merge with a merge commit, after one approving review.
7. `.github/workflows/release.yml` releases from `master`, then merges `master` into
   `develop`.

## The release pull request that follows

`.github/workflows/release_pr.yml` is written to run after each release, but is currently
disabled in GitHub Actions. If it is enabled or run by hand, it can open a
"Release vX.Y.Z" pull request that carries `develop` into `master` and deploy it to the
release sites. That pull request is not part of the hotfix. Do not merge it to ship a
hotfix, and do not merge it at all while `develop` holds unreleased major work.

## The backmerge

The workflow tries a fast-forward of `develop` first, then a merge commit. If both conflict,
it opens a "Backmerge master → develop" pull request from
`backmerge/master-into-develop-<sha>`. Check that the release run succeeded: a refused push
to `develop` fails the run and opens no pull request.

## Resolving a conflict pull request

1. Fetch, check out the branch and merge `origin/develop` into it:
   `git fetch origin && git switch backmerge/master-into-develop-<sha> && git merge origin/develop`.
2. Resolve each conflict by hand. Never use `-X ours` or `-X theirs`: that silently drops
   the hotfix or the work on `develop`.
3. For the `yalesites-org/atomic` pin in the profile's `composer.json`: keep `develop`'s pin
   if it is a newer major than `master`'s, otherwise take the newer version.
4. Push the branch, wait for checks, and merge the pull request with a merge commit.
