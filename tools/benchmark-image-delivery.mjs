#!/usr/bin/env node

import fs from 'node:fs';
import http from 'node:http';
import https from 'node:https';
import { performance } from 'node:perf_hooks';

function parseArgs(argv) {
    const args = {};
    for (let i = 0; i < argv.length; i++) {
        const key = argv[i];
        if (!key.startsWith('--')) continue;
        const next = argv[i + 1];
        if (next === undefined || next.startsWith('--')) {
            args[key.slice(2)] = true;
        } else {
            args[key.slice(2)] = next;
            i++;
        }
    }
    return args;
}

const args = parseArgs(process.argv.slice(2));
const base = new URL(args.base || 'http://127.0.0.1:8089');
const urlsFile = args.urls;
const concurrency = Math.max(1, Number(args.concurrency || 20));
const durationSeconds = Math.max(1, Number(args.duration || 15));
const warmupSeconds = Math.max(0, Number(args.warmup || 5));
const timeoutMs = Math.max(100, Number(args.timeout || 10000) * 1000);
const rate = Math.max(0, Number(args.rate || 0));

if (!urlsFile) {
    console.error('Usage: node tools/benchmark-image-delivery.mjs --urls urls.txt [--base URL] [--concurrency N] [--rate RPS] [--duration S] [--warmup S]');
    process.exit(2);
}

const urls = fs.readFileSync(urlsFile, 'utf8')
    .split(/\r?\n/)
    .map((line) => line.trim())
    .filter((line) => line && !line.startsWith('#'))
    .map((line) => new URL(line, base));

if (urls.length === 0) {
    console.error('URL list is empty');
    process.exit(2);
}

const transport = base.protocol === 'https:' ? https : http;
const agent = new transport.Agent({
    keepAlive: true,
    maxSockets: Math.max(concurrency, 1),
    maxFreeSockets: Math.max(concurrency, 1),
    rejectUnauthorized: args.insecure ? false : true,
});

function percentile(sorted, p) {
    if (sorted.length === 0) return 0;
    const index = Math.min(sorted.length - 1, Math.ceil((p / 100) * sorted.length) - 1);
    return sorted[Math.max(0, index)];
}

function request(url) {
    return new Promise((resolve) => {
        const started = performance.now();
        const req = transport.request(url, {
            method: 'GET',
            agent,
            headers: { 'accept-encoding': 'identity', connection: 'keep-alive' },
        }, (res) => {
            let bytes = 0;
            res.on('data', (chunk) => { bytes += chunk.length; });
            res.on('end', () => resolve({
                ok: res.statusCode === 200 || res.statusCode === 206,
                status: res.statusCode || 0,
                bytes,
                ms: performance.now() - started,
            }));
        });
        req.setTimeout(timeoutMs, () => req.destroy(new Error('timeout')));
        req.on('error', () => resolve({
            ok: false,
            status: 0,
            bytes: 0,
            ms: performance.now() - started,
        }));
        req.end();
    });
}

let cursor = 0;
function nextUrl() {
    const url = urls[cursor % urls.length];
    cursor++;
    return url;
}

async function runPhase(seconds, useRate) {
    const samples = [];
    const statuses = new Map();
    let bytes = 0;
    let errors = 0;
    let inflight = 0;
    const stopAt = performance.now() + seconds * 1000;
    const start = performance.now();

    const record = (result) => {
        samples.push(result.ms);
        statuses.set(result.status, (statuses.get(result.status) || 0) + 1);
        bytes += result.bytes;
        if (!result.ok) errors++;
    };

    if (useRate) {
        const interval = 1000 / rate;
        await new Promise((resolve) => {
            const timer = setInterval(() => {
                if (performance.now() >= stopAt) {
                    clearInterval(timer);
                    resolve();
                    return;
                }
                inflight++;
                request(nextUrl()).then((result) => {
                    record(result);
                    inflight--;
                });
            }, interval);
        });
        while (inflight > 0) await new Promise((resolve) => setTimeout(resolve, 10));
    } else {
        const workers = Array.from({ length: concurrency }, async () => {
            while (performance.now() < stopAt) {
                record(await request(nextUrl()));
            }
        });
        await Promise.all(workers);
    }

    const elapsed = (performance.now() - start) / 1000;
    const sorted = samples.slice().sort((a, b) => a - b);
    return {
        mode: useRate ? 'open-loop' : 'closed-loop',
        seconds: elapsed,
        requests: samples.length,
        requests_per_second: samples.length / elapsed,
        bytes_per_second: bytes / elapsed,
        errors,
        statuses: Object.fromEntries([...statuses.entries()].sort((a, b) => a[0] - b[0])),
        latency_ms: {
            p50: percentile(sorted, 50),
            p95: percentile(sorted, 95),
            p99: percentile(sorted, 99),
            max: sorted.length ? sorted[sorted.length - 1] : 0,
        },
    };
}

if (warmupSeconds > 0) {
    await runPhase(warmupSeconds, false);
}

const result = await runPhase(durationSeconds, rate > 0);
result.config = {
    base: base.toString(),
    urls: urls.length,
    concurrency,
    rate: rate || null,
    duration_seconds: durationSeconds,
};

console.log(JSON.stringify(result, null, 2));
agent.destroy();
