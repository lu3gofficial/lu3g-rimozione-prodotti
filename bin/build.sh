#!/bin/sh
# Crea dist/lu3g-rimozione-prodotti.zip (cartella lu3g-rimozione-prodotti/ all'interno), il pacchetto che WordPress installa e aggiorna.
# Esclude i file che servono solo allo sviluppo (git, script, automazioni, prove).
set -e
cd "$(dirname "$0")/.."
rm -rf dist && mkdir -p dist/lu3g-rimozione-prodotti
cp -R lu3g-rimozione-prodotti.php uninstall.php readme.txt README.md CHANGELOG.md includes assets languages dist/lu3g-rimozione-prodotti/
(cd dist && zip -rq lu3g-rimozione-prodotti.zip lu3g-rimozione-prodotti -x '*.DS_Store')
rm -rf dist/lu3g-rimozione-prodotti
echo "dist/lu3g-rimozione-prodotti.zip"
