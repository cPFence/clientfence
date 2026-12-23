import { copyFile } from 'fs/promises';
import { fileURLToPath } from 'url';
import { dirname, resolve } from 'path';
import {
  buildCssFile,
  buildJsFile,
  ensureDir,
  sharedLoaders,
  writeAssetManifest,
} from './tools/esbuild-helpers.mts';
import { EDITOR_LANGUAGES } from './editor/languages.mts';

const __dirname = dirname(fileURLToPath(import.meta.url));
const rootDir = resolve(__dirname, '..');
const outputDir = resolve(rootDir, 'src/public/assets');
const nodeModulesDir = resolve(rootDir, 'node_modules');
const isProduction = process.env.NODE_ENV === 'production';

async function build() {
  await ensureDir(resolve(outputDir, 'js'));
  await ensureDir(resolve(outputDir, 'css'));
  await ensureDir(resolve(outputDir, 'editor/translations'));

  await buildJsFile({
    entryPoint: resolve(__dirname, 'core/clientfence.ts'),
    outfile: resolve(outputDir, 'js/clientfence.js'),
    isProduction,
    drop: [],
  });

  await buildJsFile({
    entryPoint: resolve(__dirname, 'core/api.ts'),
    outfile: resolve(outputDir, 'js/api.js'),
    isProduction,
    drop: [],
  });

  await buildJsFile({
    entryPoint: resolve(__dirname, 'editor/ckeditor.ts'),
    outfile: resolve(outputDir, 'editor/ckeditor.js'),
    isProduction,
    drop: [],
    loader: {
      ...sharedLoaders,
      '.svg': 'dataurl',
    },
  });

  await Promise.all(EDITOR_LANGUAGES.map((code) => copyFile(
    resolve(nodeModulesDir, `ckeditor5/dist/translations/${code}.umd.js`),
    resolve(outputDir, `editor/translations/${code}.js`),
  )));

  await buildCssFile({
    entryPoint: resolve(__dirname, 'styles/markdown.css'),
    outfile: resolve(outputDir, 'css/markdown.css'),
    nodeModulesDir,
    isProduction,
  });

  await buildCssFile({
    entryPoint: resolve(__dirname, 'styles/loader.css'),
    outfile: resolve(outputDir, 'css/loader.css'),
    nodeModulesDir,
    isProduction,
  });

  await buildCssFile({
    entryPoint: resolve(__dirname, 'styles/tooltip.css'),
    outfile: resolve(outputDir, 'css/tooltip.css'),
    nodeModulesDir,
    isProduction,
  });

  const manifest = {
    'js/clientfence.js': '/public/assets/js/clientfence.js',
    'js/api.js': '/public/assets/js/api.js',
    'css/markdown.css': '/public/assets/css/markdown.css',
    'css/loader.css': '/public/assets/css/loader.css',
    'css/tooltip.css': '/public/assets/css/tooltip.css',
    'editor/ckeditor.js': '/public/assets/editor/ckeditor.js',
    'editor/ckeditor.css': '/public/assets/editor/ckeditor.css',
  };

  await writeAssetManifest(outputDir, manifest);
}

build().catch((error) => {
  console.error('Core frontend build failed:', error);
  process.exit(1);
});
