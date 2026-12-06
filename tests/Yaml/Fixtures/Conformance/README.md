# YAML Test Suite

Expanded fixtures from [yaml/yaml-test-suite](https://github.com/yaml/yaml-test-suite),
tag `data-2022-01-17`, revision `6e6c296ae9c9d2d5c4134b4b64d01b29ac19ff6f`.
The upstream MIT license is retained in `License`.

Original files are copied without changing their bytes. Each case has an
`in.yaml`, a title in `===`, and `test.event`. The `error` file marks invalid
syntax. Cases may have numbered subdirectories. Optional `in.json`, `out.yaml`,
and `emit.yaml` provide independent value and emission expectations.

Each `expected.json` is generated from its neighboring `in.json` with `jq -s .`,
turning the JSON document stream into one array without using the YAML parser.
