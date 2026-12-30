#!/bin/sh
# Genera dist/payway-magento.zip con el último commit. Se descomprime en la raíz de Magento.
set -e
cd "$(dirname "$0")/.."
mkdir -p dist
git archive --format=zip --prefix=app/code/Csfm/Payway/ --add-file=LICENSE -o dist/payway-magento.zip HEAD:src
echo "dist/payway-magento.zip"
