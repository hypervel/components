# Upstream

This package ports eemeli/yaml v3 from revision
`7d51eae6250bf0143ba6c9fb386c44de79f75e10`. Its ISC license is retained in
`licenses/eemeli-yaml.txt`.

| Upstream | PHP owner |
| --- | --- |
| `parse/lexer.ts` | `Parsing/Lexer.php` |
| `parse/parser.ts`, `parse/cst*.ts` | `Cst/` |
| `compose/` | `Parsing/` |
| `doc/`, `nodes/` | Documents, nodes, and operation contexts |
| `schema/` | `Schema/` and exact integer handling |
| `stringify/` | `Serialization/` |
| `errors.ts`, `parse/line-counter.ts` | Diagnostics and source positions |
| `visit.ts` | Document traversal |

Compare source and tests together when updating. Preserve the PHP contracts for
exact integers, array-key collisions, resource limits, and operation-local state.
Offsets address normalized UTF-8 bytes, not JavaScript UTF-16 code units. Follow
YAML 1.2.2 where upstream behavior disagrees with the specification, including
explicit string-tagged merge keys, integer-spelled floats, duplicate directives,
exact document markers, and lone-CR line breaks. Stream-level document suffixes
do not emit document-mode lexemes or phantom CST documents; the independent
HWV9, QT73 and M7A3 fixtures define those boundaries. Preserve the corrected CST
root-edit and visitor callback contracts. Record scalar line starts at lexeme
consumption, including error-recovery paths. Consume synthetic `FlowErrorEnd`
lexemes directly in `Cst\Parser::step()` so stray flow openers do not leak into
CST tokens or cause out-of-range offsets at EOF. `Frontmatter.php` and
`Frontmatter/` are Hypervel-native additions outside the `eemeli/yaml` port. Run
conformance, native conversion, editing, and emission tests after changes;
JavaScript snapshots are not PHP value expectations.
