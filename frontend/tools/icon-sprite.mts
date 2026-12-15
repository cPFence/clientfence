import { basename, resolve } from 'path';
import { access, mkdir, readFile, writeFile } from 'fs/promises';
import { DOMParser, XMLSerializer } from '@xmldom/xmldom';

async function fileExists(filePath) {
  try {
    await access(filePath);

    return true;
  } catch {
    return false;
  }
}

function normalizeIconEntry(entry, defaultVariant) {
  if (typeof entry === 'string') {
    return {
      name: entry,
      variant: defaultVariant,
      optional: false,
    };
  }

  return {
    name: entry.name,
    variant: entry.variant || defaultVariant,
    optional: entry.optional || false,
    dynamic: entry.dynamic || false,
  };
}

export async function resolveIconFiles(options) {
  const {
    manifestPath,
    sources,
  } = options;

  const manifest = JSON.parse(await readFile(manifestPath, 'utf8'));
  const defaultVariant = manifest.defaultVariant || 'outline';
  const icons = manifest.icons.map((entry) => normalizeIconEntry(entry, defaultVariant));
  const iconFiles = [];
  const missingIcons = [];
  const sourceCounts = new Map();

  for (const icon of icons) {
    let resolvedIcon = null;

    // ClientFence: the manifest's "map" draws an icon id from another file (Bootstrap Icons under the old Tabler ids).
    const file = manifest.map?.[icon.name] ?? icon.name;

    for (const source of sources) {
      const iconPath = resolve(source.dir, source.variant ? `${file}.svg` : `${icon.variant}/${file}.svg`);

      if (await fileExists(iconPath)) {
        resolvedIcon = {
          name: icon.name,
          path: iconPath,
          source: source.name,
          variant: source.variant || icon.variant,
          dynamic: icon.dynamic,
        };
        break;
      }
    }

    if (!resolvedIcon && !icon.optional) {
      missingIcons.push(`${icon.name} (${icon.variant})`);
      continue;
    }

    if (!resolvedIcon) {
      continue;
    }

    sourceCounts.set(resolvedIcon.source, (sourceCounts.get(resolvedIcon.source) || 0) + 1);
    iconFiles.push(resolvedIcon);
  }

  if (missingIcons.length > 0) {
    throw new Error(`Missing required icons: ${missingIcons.join(', ')}`);
  }

  return {
    iconFiles,
    report: {
      total: iconFiles.length,
      sources: Object.fromEntries(sourceCounts),
    },
  };
}

export async function generateIconSprite(options) {
  const {
    outputDir,
    iconFiles,
    sprite = 'icons-sprite.svg',
  } = options;

  const svgFiles = iconFiles ?? [];

  if (svgFiles.length === 0) {
    console.error('No SVG icon files found');
    return;
  }

  const svgNamespace = 'http://www.w3.org/2000/svg';
  const parser = new DOMParser();
  const spriteDocument = parser.parseFromString(
    `<?xml version="1.0" encoding="utf-8"?><svg xmlns="${svgNamespace}" xmlns:xlink="http://www.w3.org/1999/xlink"/>`,
    'image/svg+xml',
  );
  const symbolIds = new Set<string>();
  // The host SVG controls icon dimensions. Source classes could match styles on the host page.
  const skippedAttributes = new Set(['class', 'height', 'id', 'width', 'xmlns']);

  for (const icon of svgFiles) {
    const filePath = typeof icon === 'string' ? icon : icon.path;
    const id = typeof icon === 'string' ? basename(icon, '.svg') : icon.name;
    if (symbolIds.has(id)) {
      continue;
    }

    const content = await readFile(filePath, 'utf8');
    const { documentElement: source } = parser.parseFromString(content, 'image/svg+xml');
    if (source?.localName !== 'svg' || source.namespaceURI !== svgNamespace) {
      throw new Error(`Expected an SVG document in ${filePath}`);
    }

    const symbol = spriteDocument.createElementNS(svgNamespace, 'symbol');
    symbol.setAttribute('id', id);
    for (const attribute of Array.from(source.attributes)) {
      if (!skippedAttributes.has(attribute.name)) {
        symbol.setAttributeNS(attribute.namespaceURI, attribute.name, attribute.value);
      }
    }
    for (const child of Array.from(source.childNodes)) {
      symbol.appendChild(spriteDocument.importNode(child, true));
    }

    spriteDocument.documentElement.appendChild(symbol);
    symbolIds.add(id);
  }

  await mkdir(outputDir, { recursive: true });
  await writeFile(resolve(outputDir, sprite), new XMLSerializer().serializeToString(spriteDocument));

  console.log(`  Generated sprite with ${symbolIds.size} icons`);
}

function formatSourceReport(sources) {
  return Object.entries(sources)
    .sort(([left], [right]) => left.localeCompare(right))
    .map(([source, count]) => `${source}=${count}`)
    .join(', ');
}

export async function buildIconSprite(options) {
  const {
    manifestPath,
    outputDir,
    sources,
    sprite,
  } = options;

  const { iconFiles, report } = await resolveIconFiles({
    manifestPath,
    sources,
  });

  await generateIconSprite({
    outputDir,
    iconFiles,
    sprite,
  });

  console.log(`  Icon sources: ${formatSourceReport(report.sources)}`);

  return report;
}
