# GitHub split repositories

Use this guide when asked to provision, configure, or audit Hypervel splits. Run commands from `hypervel/components` with GitHub admin access. For an audit, use only the read commands. Keep development, CI, and publishing in `components`.

## Identify the destinations

Match [bin/split.sh](../../bin/split.sh). Each immediate directory under `src/` or `skeletons/` publishes to `hypervel/<directory-name>`. Include forks. Check new packages on their source branch before merge.

```bash
git fetch origin 0.4
git ls-tree -d --name-only origin/0.4 src/ skeletons/
gh api --paginate 'orgs/hypervel/repos?type=public&per_page=100' \
  --jq '.[] | [.name,.description,.archived,.default_branch] | @tsv'
```

For an organization-wide pass, also check unarchived read-only splits outside the current tree, including empty destinations. Reconcile the list before writing. Descriptions can be stale. Preserve archived repositories and unrelated projects.

## Prepare each repository

Set `name` to the directory name. Substitute `framework metapackage`, `Hypervel application skeleton`, or `React starter kit` for `$name component` where applicable. Check organization access before treating a 404 as a missing repo.

```bash
name=example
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

Read the settings before and after. Apply only missing changes. Space bulk writes at least a second apart. Allow for stale security flags and cached public pages before reporting differences.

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
- **Automation** — Keep Pages, Actions, CodeQL default setup, automatic Copilot reviews, and Dependabot version and security update PRs off. If enabled, disable security updates with `gh api -X DELETE "repos/$repo/automated-security-fixes"`. Keep the dependency graph, Dependabot alerts, secret scanning, and push protection on.
- **Reporting** — Keep private vulnerability reporting off on splits. Inherit `SECURITY.md` from `hypervel/.github` directing reports to [the framework's private reporting channel](https://github.com/hypervel/components#security-vulnerabilities). Flag a missing policy once for the organization. Never add files to a split.
- **About** — Show the description, sponsor, license, and releases/tags. Hide unused packages, deployments, and environments where available. Verify UI-only options in GitHub and distinguish unchecked settings from confirmed values.

## Publish and check delivery

1. Before merge, run `bash bin/split.sh "$name" --check` at a commit containing the package. A missing destination blocks the full split. This checks read access only. Running without `--check` publishes the current branch.
2. On a push to `0.4`, [the split workflow](../../.github/workflows/split.yml) publishes to `0.4`. Verify `git ls-remote --symref "git@github.com:$repo.git" HEAD refs/heads/0.4`. If the published branch exists but isn't the default, run `gh api -X PATCH "repos/$repo" -f default_branch=0.4 --jq .default_branch`. Preserve other branches. Empty repositories cannot change defaults.
3. For splits with `composer.json`, check `https://packagist.org/packages/<vendor>/<package>.json` for the correct repository. The HTML page can redirect missing packages to search. Verify the auto-update notice on the package page and an active `packagist.org` hook for `push` and `repository_advisory`. Use [Packagist's GitHub integration](https://packagist.org/about#how-to-update-packages) for submission and hook setup when authorized. Never copy hook credentials or remove unrelated integrations.
