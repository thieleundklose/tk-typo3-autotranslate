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
$_EXTKEY = $manifest['extra']['typo3/cms']['extension-key'];
$EM_CONF = [];
require 'ext_emconf.php';

$release = $EM_CONF[$_EXTKEY];
$version = $release['version'];
if (!preg_match('/^\d+\.\d+\.\d+(?:[-+][\w.-]+)*$/D', $version)) {
    throw new RuntimeException('Invalid extension version in ext_emconf.php.');
}

// TER uses the archived composer.json to generate Classic mode autoload metadata.
$manifest['autoload']['psr-4'] = $release['autoload']['psr-4'];

// TYPO3 14.2.0 reads the version from the top-level field.
$manifest['version'] = $version;
$manifest['extra']['typo3/cms']['Package']['providesPackages'] = [
    'deeplcom/deepl-php' => '',
    'php-http/discovery' => '',
    'php-http/multipart-stream-builder' => '',
];

$json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
if (file_put_contents('composer.json', $json . "\n") === false) {
    throw new RuntimeException('Cannot write the TER Composer manifest.');
}

echo $_EXTKEY . '_' . $version . '.zip';
PHP
)

zip -q -j "$archive" "$staging_directory/composer.json"
mv -- "$archive" ".Build/$archive_name"
printf '%s\n' ".Build/$archive_name"
