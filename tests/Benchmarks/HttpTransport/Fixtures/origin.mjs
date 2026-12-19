import { readFileSync } from 'node:fs';
import { createServer as http } from 'node:http';
import { createServer as https } from 'node:https';
import { setTimeout as sleep } from 'node:timers/promises';
import { createInertiaApp } from '@inertiajs/react';
import { createElement } from 'react';
import { renderToString } from 'react-dom/server';

const render = await createInertiaApp({
    resolve: () => ({ message }) => createElement('main', null, message),
});
const identities = new WeakMap();
let accepted = 0;

async function handle(request, response) {
    const { socket } = request;
    if (!identities.has(socket)) {
        identities.set(socket, ++accepted);
    }

    const chunks = [];
    for await (const chunk of request) {
        chunks.push(chunk);
    }
    const page = JSON.parse(Buffer.concat(chunks).toString());
    if (page.props.delay) {
        await sleep(page.props.delay);
    }

    response.setHeader('X-Benchmark-Connection', identities.get(socket));
    response.setHeader('X-Benchmark-Traced', request.headers['sentry-trace'] ? 'yes' : 'no');
    if (request.url === '/render') {
        response.setHeader('Content-Type', 'application/json');
        response.end(JSON.stringify(await render(page, renderToString)));
    } else if (request.url === '/truncated') {
        response.setHeader('Content-Length', '100');
        response.setHeader('Connection', 'close');
        response.end('partial');
    } else {
        response.end(page.props.message.repeat(page.props.copies));
    }
}

const [cert, key] = process.argv.slice(2);
for (const server of [http(handle), https({ cert: readFileSync(cert), key: readFileSync(key) }, handle)]) {
    server.listen(0, '127.0.0.1', () => console.log(server.address().port));
}
