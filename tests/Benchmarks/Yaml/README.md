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
