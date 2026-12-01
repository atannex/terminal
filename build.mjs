import * as esbuild from 'esbuild';

const watch = process.argv.includes('--watch');

// One script and one stylesheet (xterm.css with ours), served by the package's asset route.
const options = {
    entryPoints: { terminal: 'resources/js/index.js' },
    bundle: true,
    format: 'esm',
    target: ['es2020'],
    outdir: 'dist',
    minify: !watch,
    sourcemap: watch ? 'inline' : false,
    legalComments: 'none',
    logLevel: 'info',
};

if (watch) {
    const ctx = await esbuild.context(options);
    await ctx.watch();
} else {
    await esbuild.build(options);
}
