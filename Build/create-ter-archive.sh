#!/usr/bin/env bash
set -euo pipefail

cd -- "$(dirname -- "$0")/.."
mkdir -p .Build

staging_directory=$(mktemp -d "$PWD/.Build/ter.XXXXXXXX")
trap 'rm -rf -- "$staging_directory"' EXIT
archive="$staging_directory/package.zip"

git archive --format=zip --output="$archive" HEAD -- . ':(exclude)Build/create-ter-archive.sh'
unzip -p "$archive" composer.json > "$staging_directory/composer.json"
unzip -p "$archive" ext_emconf.php > "$staging_directory/ext_emconf.php"

archive_name=$(
    cd -- "$staging_directory" || exit 1
    php <<'PHP'
<?php
$manifest = json_decode(file_get_contents('composer.json'), true, 512, JSON_THROW_ON_ERROR);
$version = $manifest['extra']['typo3/cms']['version'] ?? null;
if (!is_string($version) || !preg_match('/^\d+\.\d+\.\d+(?:[-+][\w.-]+)*$/D', $version)) {
    throw new RuntimeException('Invalid extension version in composer.json.');
}

$_EXTKEY = $manifest['extra']['typo3/cms']['extension-key'];
$EM_CONF = [];
require 'ext_emconf.php';

$release = $EM_CONF[$_EXTKEY];

// In a checkout TYPO3 Classic uses the classmap, while Composer excludes bundled SDKs.
// The TER archive uses explicit namespace mappings for all bundled libraries.
$manifest['autoload']['psr-4'] = $release['autoload']['psr-4'];
unset($manifest['autoload']['classmap'], $manifest['autoload']['exclude-from-classmap']);

// Keep the top-level version in the archive for TYPO3 14.2.0.
$manifest['version'] = $version;
unset($manifest['extra']['typo3/cms']['version']);

$json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
if (file_put_contents('composer.json', $json . "\n") === false) {
    throw new RuntimeException('Cannot write the TER Composer manifest.');
}

// Ship static legacy metadata so tools can read it independently of the manifest.
$legacyMetadata = "<?php\n\n" . '$EM_CONF[$_EXTKEY] = ' . var_export($release, true) . ";\n";
if (file_put_contents('ext_emconf.php', $legacyMetadata) === false) {
    throw new RuntimeException('Cannot write the TER extension metadata.');
}

echo $_EXTKEY . '_' . $version . '.zip';
PHP
)

zip -q -j "$archive" "$staging_directory/composer.json" "$staging_directory/ext_emconf.php"
mv -- "$archive" ".Build/$archive_name"
printf '%s\n' ".Build/$archive_name"
