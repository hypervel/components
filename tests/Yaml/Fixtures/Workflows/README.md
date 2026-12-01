# Workflow Fixtures

`preserves-source-info-basic.yml` and `step-run.yml` are unchanged copies of
`workflow-parser/testdata/reader/` files from
[Actions language services](https://github.com/actions/languageservices) at
`4043eda158e16579cc5fb1b0b07a4bce2a76f0b5`. Their MIT license is in `LICENSE`.
Each contains test settings, workflow YAML, and Actions-specific expected output
as separate documents. YAML tests use the workflow document without interpreting
expressions or asserting the Actions application's transformations.

`build.yml` and `deployment.yml` are package-owned examples for editing workflows
and multi-document manifests.
