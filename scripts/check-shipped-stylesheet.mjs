/**
 * Fails when shipped code uses a style that the live site's stylesheet lacks.
 *
 * Builds the stylesheet twice in a temporary folder that holds only what the Dockerfile's frontend
 * stage copies: once as it ships, and once with Tailwind also reading every folder of shipped code.
 * A style found only in the second build works on nobody's screen. To fix a failure, give the folder
 * that uses the style an @source line in resources/css/app.css and a COPY line in the Dockerfile.
 */
import { execFileSync } from 'node:child_process';
import { appendFileSync, cpSync, mkdtempSync, readdirSync, readFileSync, rmSync, symlinkSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';

const root = resolve(import.meta.dirname, '..');
const shippedCode = ['app', 'bootstrap', 'config', 'database', 'resources', 'routes'];

const frontendStage = readFileSync(join(root, 'Dockerfile'), 'utf8').match(/^FROM \S+ AS frontend$([\s\S]*?)^FROM /m)?.[1] ?? '';
const copied = [...frontendStage.matchAll(/^COPY (.+) \S+$/gm)].flatMap(([, sources]) => sources.split(/\s+/));

const build = mkdtempSync(join(tmpdir(), 'shipped-stylesheet-'));

/** @returns {Set<string>} the class names the stylesheet defines, as written in the CSS */
function buildClasses() {
    execFileSync(join(root, 'node_modules/.bin/vite'), ['build', '--logLevel', 'error'], { cwd: build, stdio: 'inherit' });
    const assets = join(build, 'public/build/assets');
    const css = readFileSync(join(assets, readdirSync(assets).find((file) => file.endsWith('.css'))), 'utf8');

    return new Set(css.match(/\.(?:\\[0-9a-f]{1,6} ?|\\.|[a-z_-])(?:\\.|[\w-])*/gi));
}

try {
    copied.forEach((source) => cpSync(join(root, source), join(build, source), { recursive: true }));
    symlinkSync(join(root, 'node_modules'), join(build, 'node_modules'));

    const shipped = buildClasses();
    appendFileSync(
        join(build, 'resources/css/app.css'),
        shippedCode.map((folder) => `\n@source "${join(root, folder)}";`).join(''),
    );
    const missing = [...buildClasses()].filter((name) => !shipped.has(name));

    if (missing.length > 0) {
        console.error(`Used in shipped code but missing from the live site's stylesheet:\n  ${missing.sort().join('\n  ')}`);
        process.exitCode = 1;
    } else {
        console.log(`Shipped stylesheet check passed (${shipped.size} classes).`);
    }
} finally {
    rmSync(build, { recursive: true, force: true });
}
