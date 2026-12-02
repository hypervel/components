# JSON Edge Cases

The unchanged `test_parsing` and `test_transform` inputs come from
[nst/JSONTestSuite](https://github.com/nst/JSONTestSuite) at
`984defc2deaa653cb73cd29f4144a720ec9efe7c`, the revision used by the eemeli/yaml
reference. Its MIT license is in `LICENSE`.

`y_` inputs are valid JSON. YAML rejects their duplicate-key cases. `n_` inputs
are invalid JSON, not necessarily invalid YAML; `i_` inputs have
implementation-dependent JSON behavior. Accepted YAML must survive emission
and reparsing with the same resolved values and node kinds. Invalid encodings
and depth-limit cases must fail with structured parse errors, not crashes.
Transform fixtures with duplicate keys or invalid Unicode have explicit YAML
error expectations; other transform fixtures must succeed.
