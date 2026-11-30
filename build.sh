#!/usr/bin/env bash
# Erzeugt dist/module_<modul>-<version>.zip für "Externes Modul bereitstellen"
# Aufruf: ./build.sh              (Modul hausverwaltung)
#         ./build.sh mojeracun    (Modul moj-eRačun)
set -euo pipefail
cd "$(dirname "$0")"
MOD="${1:-hausverwaltung}"
DESC=$(ls "$MOD"/core/modules/mod*.class.php | head -1)
VER=$(grep -oP "this->version = '\K[^']+" "$DESC")
mkdir -p dist
rm -f "dist/module_$MOD-$VER.zip"
zip -qr "dist/module_$MOD-$VER.zip" "$MOD" -x '*.DS_Store'
echo "dist/module_$MOD-$VER.zip"
