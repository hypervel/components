# GitHub split repositories

Use this guide when asked to provision, configure, or audit Hypervel splits. Run commands from `hypervel/components` with GitHub admin access. For an audit, perform the read-only checks and report differences. Keep development, CI, and publishing in `components`.

## Identify the destinations

Match [bin/split.sh](../../bin/split.sh). Each immediate directory under `src/` or `skeletons/` publishes to `hypervel/<directory-name>`. Include forks. Use the default branch of `hypervel/components` even when working on a feature branch.

```bash
branch=$(gh api repos/hypervel/components --jq .default_branch)
git fetch origin "$branch"
git ls-tree -d --name-only "origin/$branch" src/ skeletons/
gh api --paginate 'orgs/hypervel/repos?type=public&per_page=100' \
  --jq '.[] | [.name,.description,.archived,.default_branch] | @tsv'
```

For an organization-wide pass, also check unarchived read-only splits outside the current tree, including empty destinations. Reconcile the list before writing. Descriptions can be stale. Preserve archived repositories and unrelated projects.

## Prepare each repository

Set `package_path` to the directory from the listing or the pending PR. Substitute `framework metapackage`, `Hypervel application skeleton`, or `React starter kit` for `$name component` where applicable. Check organization access before treating a 404 as a missing repo.

```bash
package_path=src/example
name=${package_path##*/}
repo="hypervel/$name"
description="[READ ONLY] Subtree split of the $name component (see hypervel/components)"
```

For an existing repo, check open work and automation. Disabling PRs hides existing PRs. Closing them requires a separate request. Actions settings affect every branch. Check `gh api "repos/$repo/actions/workflows"` and recent runs before disabling Actions. Preserve live CI on other release lines unless its removal is approved.

For a missing repo, create an empty destination.

```bash
gh api --method POST orgs/hypervel/repos -f name="$name" -f description="$description" \
  -f visibility=public -F auto_init=false -F has_issues=false -F has_wiki=false \
  -F has_projects=false -F has_downloads=false --jq .html_url
```

The first split supplies the files and branch. Apply the settings below even on a new repo. Creation alone can leave PRs enabled.

## Configure and verify

Read the settings before and after. Apply only missing changes. Skip the Actions update on repos with live CI. Space bulk writes at least a second apart. Allow for stale security flags and cached public pages before reporting differences.

```bash
gh api -X PATCH "repos/$repo" -f description="$description" \
  -F has_pull_requests=false -F has_issues=false -F has_projects=false \
  -F has_wiki=false -F has_downloads=false -F is_template=false \
  -F web_commit_signoff_required=false --silent
id=$(gh api "repos/$repo" --jq .node_id)
gh api graphql -f id="$id" -f query='mutation($id:ID!){
  updateRepository(input:{repositoryId:$id,hasSponsorshipsEnabled:true,hasDiscussionsEnabled:false}){
    repository{nameWithOwner hasSponsorshipsEnabled hasDiscussionsEnabled}
  }}'
gh api -X PUT "repos/$repo/actions/permissions" -F enabled=false
gh api -X PUT "repos/$repo/vulnerability-alerts"
gh api -X PATCH "repos/$repo" -f 'security_and_analysis[secret_scanning][status]=enabled' \
  -f 'security_and_analysis[secret_scanning_push_protection][status]=enabled' --silent
```

Verify with the following reads.

```bash
gh api "repos/$repo" --jq '{visibility,description,default_branch,archived,is_template,
  has_pull_requests,has_issues,has_projects,has_wiki,has_downloads,has_pages,
  web_commit_signoff_required,security_and_analysis}'
gh api graphql -f owner=hypervel -f name="$name" -f query='query($owner:String!,$name:String!){
  repository(owner:$owner,name:$name){hasDiscussionsEnabled hasSponsorshipsEnabled
    fundingLinks{url} hasVulnerabilityAlertsEnabled isSecurityPolicyEnabled}}'
for setting in actions/permissions immutable-releases private-vulnerability-reporting code-scanning/default-setup; do
  gh api "repos/$repo/$setting"
done
gh api "repos/$repo/hooks" --jq 'map([.active,.events,(.config.url | split("/")[2] | split("@") | last)])'

# After the first push, check the effective commit setting on the public page.
sha=$(gh api "repos/$repo/commits/HEAD" --jq .sha)
curl -fsSL --compressed "https://github.com/$repo/commit/$sha" | grep -oE '"commitCommentsEnabled":(true|false)'
```

- **General** — Public, unarchived, GitHub Archive Program enabled. Leave merge methods alone.
- **Commit comments** — In Settings → General → Commits, clear **Allow comments on individual commits**. This UI setting is independent of PRs and can override the organization default. Look for `commitCommentsEnabled: false`. A missing field or signed-out `canComment: false` proves nothing.
- **Sponsorships** — Enable on every repo. Inherit [the organization's funding file](https://github.com/hypervel/.github/blob/main/.github/FUNDING.yml). Funding links can resolve when the button is hidden. Check the flag and the public Sponsor button after the first push.
- **Publishing** — Verify immutable releases are enabled and enforced by the owner. Keep Git LFS objects out of archives. Leave branch and tag rules unchanged. The publisher force-pushes branches and tags split commits directly. Release immutability only protects tags attached to immutable GitHub Releases.
- **Automation** — Keep Pages, CodeQL default setup, automatic Copilot reviews, and Dependabot version and security update PRs off. If enabled, disable security updates with `gh api -X DELETE "repos/$repo/automated-security-fixes"`. Keep the dependency graph, Dependabot alerts, secret scanning, and push protection on.
- **Reporting** — Keep private vulnerability reporting off on splits. Inherit `SECURITY.md` from `hypervel/.github` directing reports to [the framework's private reporting channel](https://github.com/hypervel/components#security-vulnerabilities). Flag a missing policy once for the organization. Never add files to a split.
- **About** — Show the description, sponsor, license, and releases/tags. Hide unused packages, deployments, and environments where available. Verify UI-only options in GitHub and distinguish unchecked settings from confirmed values.

## Publish and check delivery

Publish only directories in `src/` or `skeletons/`. The [split workflow](../../.github/workflows/split.yml) publishes to the same branch name in each destination. Confirm its push triggers include `$branch`. Use Actions for publishing. Running `bin/split.sh` locally without `--check` force-pushes the checked-out branch.

- **Package already on `$branch`** — To populate an empty destination, run `gh workflow run split.yml --repo hypervel/components --ref "$branch" -f repo="$name"` as a publishing maintainer. This publishes only that package.
- **Package awaiting merge** — Before merge, run `bash bin/split.sh "$name" --check` on the branch containing the package. This checks read access only. A missing destination blocks the full split. The merge into `$branch` triggers the split automatically.

Wait for the corresponding run to succeed. Run these checks for each package on `$branch` you're setting up or auditing.

```bash
git fetch origin "$branch"
git rev-parse "origin/$branch:$package_path"
gh api "repos/$repo/commits/$branch" --jq .commit.tree.sha
git ls-remote --symref "git@github.com:$repo.git" HEAD "refs/heads/$branch"
```

The two tree hashes must match and `HEAD` must point to `refs/heads/$branch`. If that branch exists but isn't the default, report the mismatch during an audit or fix it during setup with `gh api -X PATCH "repos/$repo" -f default_branch="$branch" --jq .default_branch`. Repeat the `ls-remote` check after changing the default. Preserve other branches.

## Register the package on Packagist

For splits with a root `composer.json`, proceed only after verifying the published files and default branch.

1. **Check registration** — Use the package name from `composer.json` to query `https://packagist.org/packages/{vendor}/{package}.json`. If registered, verify the repository URL. The HTML page can redirect missing packages to search.
2. **Authenticate** — For writes, use the owner's Packagist username and main API token (usually stored in `~/.packagist_api_token`). If either is unavailable, ask the owner for the username or token file location. Use the `Authorization: Bearer {username}:{token}` header. Never expose the token in output, command arguments, URLs, or logs.
3. **Register and import** — For missing packages, call both endpoints in order with `Content-Type: application/json` and the body `{"repository":"https://github.com/hypervel/{name}"}`.
   - `POST https://packagist.org/api/create-package`
   - `POST https://packagist.org/api/update-package`
4. **Verify publication** — Allow time for the import. Check Composer's metadata at `https://repo.packagist.org/p2/{vendor}/{package}~dev.json`. For the development version of `$branch`, verify `source.url` points to the split repo and `source.reference` matches its branch commit. Confirm the package page reports automatic updates and GitHub has an active `packagist.org` webhook for `push` and `repository_advisory`. Use [Packagist's GitHub integration](https://packagist.org/about#how-to-update-packages) if automatic setup failed. Never copy webhook credentials or remove unrelated integrations.
5. **Check maintainers** — Compare the Packagist maintainer lists of three established Hypervel packages whose split repositories are not archived. If the lists differ, check more packages and report the inconsistencies. List the maintainers missing from the new package and ask the owner which to add. Never add or remove maintainers without explicit approval. For each approved addition, use `PUT https://packagist.org/api/packages/{vendor}/{package}/maintainers/{username}` and verify the resulting maintainer list.

See the [Packagist API documentation](https://packagist.org/apidoc) for authentication and endpoint details.
