import { existsSync, readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { pathToFileURL } from 'node:url';

const [reference, workload, sizeText, operation, repetitionsText = '5'] = process.argv.slice(2);
const { parse, parseDocument, parseAllDocuments, Schema } = await import(
    pathToFileURL(resolve(reference, 'src/index.ts')).href
);
const size = Number(sizeText);
const repetitions = Number(repetitionsText);
let source = '';
if (existsSync(workload)) source = readFileSync(workload, 'utf8');
else if (workload === 'small')
    source =
        'name: Build\non: [push]\njobs:\n  build:\n    runs-on: ubuntu-latest\n    steps:\n      - run: echo ready\n';
else if (workload === 'compact-quoted') source = JSON.stringify(Array(size).fill('worker'));
else if (workload === 'quoted-prose')
    source = JSON.stringify({
        description: 'The deployment runs after the build and tests have completed successfully. '.repeat(size),
    });
else {
    for (let index = 0; index < size; ++index) {
        switch (workload) {
            case 'wide':
                source += `key${index}: {name: worker, replicas: 3, enabled: true}\n`;
                break;
            case 'script':
                source += `job${index}:\n  run: |\n    set -eu\n    echo "running step ${index}"\n    docker build --tag app:latest .\n`;
                break;
            case 'float':
                source += `value${index}: ${index}.125\n`;
                break;
            case 'stream':
                source += `---\nname: worker${index}\nreplicas: 3\n`;
                break;
            case 'aliases':
                source += `base${index}: &base${index} {name: worker, replicas: 3}\ncopy${index}: *base${index}\n`;
                break;
        }
    }
}
const shared = { schema: new Schema({ schema: 'core' }) };
const document = ['emit', 'edit', 'lookup'].includes(operation) ? parseDocument(source) : null;
const stream = operation === 'stream-emit' ? parseAllDocuments(source) : null;
function run() {
    switch (operation) {
        case 'native':
            return parse(source);
        case 'document':
            return parseDocument(source);
        case 'retained':
            return parseDocument(source, { keepSourceTokens: true });
        case 'shared':
            return parseDocument(source, shared);
        case 'emit':
            return document.toString();
        case 'stream':
            return parseAllDocuments(source);
        case 'stream-emit':
            return stream.map((document) => document.toString()).join('');
        case 'lookup':
            for (let index = 0; index < size; ++index) document.get(`key${index}`, true).get('replicas', true);
            return;
        case 'edit':
            for (let index = 0; index < size; ++index) document.get(`key${index}`, true).set('replicas', 4);
            return;
    }
}
run();
global.gc();
const baseline = process.memoryUsage().heapUsed;
let peak = baseline;
const times = [];
for (let iteration = 0; iteration < repetitions; ++iteration) {
    const start = performance.now();
    // Keep the result alive until the heap sample has been taken.
    let _result = run();
    times.push(performance.now() - start);
    peak = Math.max(peak, process.memoryUsage().heapUsed);
    _result = undefined;
}
global.gc();
times.sort((left, right) => left - right);
console.log(
    JSON.stringify({
        workload,
        size,
        operation,
        bytes: Buffer.byteLength(source),
        repetitions,
        medianMs: times[Math.floor(times.length / 2)],
        sampledHeapDelta: peak - baseline,
        retainedDelta: process.memoryUsage().heapUsed - baseline,
        maxRssKiB: process.resourceUsage().maxRSS,
    }),
);
