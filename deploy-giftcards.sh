#!/usr/bin/env bash
# Upload du système de cartes cadeaux par FTPS (certificat vérifié).
# Usage : ./deploy-giftcards.sh        (depuis n'importe où)
#   FTP_USER   optionnel (défaut : montr2770369)
#   FTP_PASS   optionnel (sinon demandé, jamais stocké)
#
# Le certificat TLS du serveur est émis pour *.lwspanel.com (l'hébergeur), pas pour
# ftp.montrouge-beaute.com. On se connecte donc à la même IP mais sous le nom
# ftp.lwspanel.com : la vérification TLS reste complète (pas de curl -k).
set -euo pipefail
cd "$(dirname "$0")"

FTP_USER="${FTP_USER:-montr2770369}"
CERT_HOST="ftp.lwspanel.com"

IP="$(dig +short ftp.montrouge-beaute.com | grep -E '^[0-9.]+$' | tail -1 || true)"
[ -n "$IP" ] || { echo "Impossible de résoudre ftp.montrouge-beaute.com"; exit 1; }

if [ -z "${FTP_PASS:-}" ]; then
  read -rsp "Mot de passe FTP pour $FTP_USER : " FTP_PASS; echo
fi

[ -f config.php ] || { echo "config.php manquant (copier config.sample.php)"; exit 1; }
if grep -q "'admin_password_hash' *=> *''" config.php; then
  echo "⚠ admin_password_hash est vide dans config.php : l'admin sera inutilisable."
  read -rp "Continuer quand même ? [o/N] " a; [ "$a" = o ] || exit 1
fi

ftp() { curl -sS --fail --ssl-reqd --resolve "$CERT_HOST:21:$IP" --user "$FTP_USER:$FTP_PASS" "$@"; }

# Sauvegarde de l'index.html en ligne avant de l'écraser
BACKUP="index.html.live-backup-$(date +%Y%m%d-%H%M%S)"
ftp "ftp://$CERT_HOST/index.html" -o "$BACKUP" && echo "Sauvegarde : $BACKUP"

FILES=(
  index.html cartes-cadeaux.php carte.php fidelite.php mentions-legales.php confidentialite.php config.php
  admin/index.php admin/fidelite.php admin/.htaccess
  lib/bootstrap.php lib/card.php lib/mail.php lib/loyalty.php lib/legal.php lib/.htaccess
  css/giftcard.css
  # Fidélité masquée pour l'instant : n'envoyer l'affiche et le QR qu'à la réouverture
  # img/qr-fidelite.svg img/qr-fidelite.png affiche-fidelite.html
  data/.htaccess
)
for f in "${FILES[@]}"; do
  ftp --ftp-create-dirs -T "$f" "ftp://$CERT_HOST/$f" && echo "→ $f"
done

echo "Terminé. Vérifiez : /data/ et /lib/bootstrap.php → 403, /cartes-cadeaux.php → 200."
