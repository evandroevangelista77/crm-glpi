#!/usr/bin/env bash
# Envia o plugin ao GLPI do laboratório e instala/atualiza.
#   tools/deploy-lab.sh                      → GLPI 12 do lab (/var/www/glpi)
#   GLPI_DIR=/var/www/glpi11test tools/deploy-lab.sh   → GLPI 11 de teste
#   tools/deploy-lab.sh outro@host           → outro servidor
set -euo pipefail
HOST="${1:-evandro@192.168.0.45}"
DIR="${GLPI_DIR:-/var/www/glpi}"
HERE="$(cd "$(dirname "$0")/.." && pwd)"
cd "$HERE"
COPYFILE_DISABLE=1 tar --exclude='.DS_Store' --exclude='.git' --exclude='docs' --exclude='demo' -czf - . | ssh "$HOST" "sudo rm -rf $DIR/plugins/crm.new && sudo mkdir -p $DIR/plugins/crm.new && sudo tar -xzmf - -C $DIR/plugins/crm.new 2>/dev/null && sudo rm -rf $DIR/plugins/crm && sudo mv $DIR/plugins/crm.new $DIR/plugins/crm && sudo chown -R www-data:www-data $DIR/plugins/crm"
ssh "$HOST" "cd $DIR && for f in \$(find plugins/crm -name '*.php'); do php -l \"\$f\" >/dev/null || echo \"ERRO em \$f\"; done; sudo -u www-data php bin/console plugin:install crm --username=glpi -n 2>&1 | tail -3; sudo -u www-data php bin/console plugin:activate crm 2>&1 | tail -2"
