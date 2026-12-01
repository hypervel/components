YAML for Hypervel
===

Documentation: https://hypervel.org/docs/yaml

## Differences From eemeli/yaml

Node ranges use byte offsets in normalized UTF-8. Use `Document::positionAt()` when you need a line and column, including a UTF-16 column for editors. Integers outside PHP’s native range are returned as `BigInteger` values.

See [the upstream mapping](UPSTREAM.md) for the source revision and [the ISC license](licenses/eemeli-yaml.txt) for derived code.

Ported from: https://github.com/eemeli/yaml
