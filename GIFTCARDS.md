# Cartes cadeaux

PHP (≥ 7.4) + SQLite (extension `pdo_sqlite`). Le reste du site reste statique.

## Fichiers
- `cartes-cadeaux.php` — page publique : commande, aperçu live de la carte, instructions de virement avec référence `CC-XXXXXX`
- `carte.php?c=CODE` — la carte (imprimable/PDF), lien envoyé à l'acheteur après validation
- `admin/index.php` — espace admin (mot de passe, session, CSRF, anti brute-force)
- `lib/` — logique (bootstrap, rendu de la carte) · `css/giftcard.css` — design de la carte
- `data/giftcards.sqlite` — base créée automatiquement au premier accès (bloquée par `.htaccess`)
- `config.php` — **à créer à partir de `config.sample.php`, jamais commité**

## Mise en place
1. `cp config.sample.php config.php`, renseigner IBAN/BIC et le hash du mot de passe :
   `php -r "echo password_hash('MOT_DE_PASSE', PASSWORD_DEFAULT), PHP_EOL;"` (en échappant les `$` si collé dans des guillemets doubles — utiliser des guillemets simples dans config.php).
2. Envoyer par FTP : `cartes-cadeaux.php carte.php admin/ lib/ css/giftcard.css index.html config.php` + dossier `data/` (avec son `.htaccess`, droits d'écriture pour PHP).
3. Vérifier que `https://montrouge-beaute.com/data/giftcards.sqlite` et `/lib/bootstrap.php` renvoient 403 (Apache). Sur nginx, bloquer `data/` et `lib/` dans la config serveur.
4. Tester : commande → e-mail reçu → admin → « Paiement reçu » → e-mail avec carte → « Débiter ».

## E-mails (Gmail)
Les e-mails partent de `montrougebeaute@gmail.com` via SMTP (`lib/mail.php`) :
1. **Commande enregistrée** (à l'acheteur) : référence + IBAN/virement, ou consigne de paiement au salon. + notification au salon.
2. **Paiement validé** (à l'acheteur) : la carte virtuelle s'affiche dans l'e-mail, avec lien pour l'imprimer.

Activation : sur le compte Gmail, activer la validation en 2 étapes puis créer un
**mot de passe d'application** (https://myaccount.google.com/apppasswords) et le mettre dans
`smtp_pass` de `config.php`. Sans `smtp_pass`, repli sur `mail()` (peu fiable).
Les échecs d'envoi sont notés dans `data/mail.log`, et l'admin affiche une alerte si l'e-mail de validation n'est pas parti.

## Règles métier
- Commande web → statut `pending` (code secret généré mais non divulgué).
- « Paiement reçu » (admin) → `active`, validité `validity_months` mois, e-mail à l'acheteur avec le lien de la carte.
- Débit atomique : refusé si solde insuffisant, carte non active ou expirée. Tout est tracé dans `transactions`.
- Vente directe au salon : onglet « + Vente en boutique » → carte créée et activée immédiatement.
- Sauvegarde : copier régulièrement `data/giftcards.sqlite`.
