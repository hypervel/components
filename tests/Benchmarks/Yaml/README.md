# YAML benchmarks

From the components root, run the same workload against PHP and a checkout of
[eemeli/yaml](https://github.com/eemeli/yaml). The Node runner imports TypeScript
source and uses `--expose-gc` between measurements.

```sh
php tests/Benchmarks/Yaml/run.php wide 1000 native 5
node --expose-gc tests/Benchmarks/Yaml/reference.mjs /path/to/eemeli-yaml wide 1000 native 5
```

The arguments after the checkout path (or after `run.php` for PHP) are the workload,
size, operation, and repetition count. Each runner prints a JSON record with the
median elapsed time and memory measurements for its runtime. A YAML file path
can take the place of a generated workload.

## Frontmatter workloads

Frontmatter workloads run through the PHP runner (`size` is the number of repeated
Markdown body paragraphs):

```sh
php tests/Benchmarks/Yaml/run.php frontmatter-absent 20000 frontmatter-parse 20
php tests/Benchmarks/Yaml/run.php frontmatter 10 frontmatter-parse 20
php tests/Benchmarks/Yaml/run.php frontmatter 20000 frontmatter-parse 20
php tests/Benchmarks/Yaml/run.php frontmatter 20000 frontmatter-split 20
php tests/Benchmarks/Yaml/run.php frontmatter 20000 frontmatter-has 20
php tests/Benchmarks/Yaml/run.php frontmatter 20000 frontmatter-strip 20
php tests/Benchmarks/Yaml/run.php frontmatter 20000 frontmatter-replace-body 20
php tests/Benchmarks/Yaml/run.php frontmatter 20000 frontmatter-replace-metadata 20
php tests/Benchmarks/Yaml/run.php frontmatter 20000 frontmatter-dump 20
php tests/Benchmarks/Yaml/run.php frontmatter-malformed 20000 frontmatter-error 20
php tests/Benchmarks/Yaml/run.php frontmatter-unclosed 20000 frontmatter-has 20
```
