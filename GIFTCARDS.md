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

## E-mails
Envoi par SMTP (`lib/mail.php`) depuis la boîte `contact@montrouge-beaute.com` (serveur `mail.montrouge-beaute.com`, port 465 SSL ; identifiants dans `config.php`) :
1. **Commande enregistrée** (à l'acheteur) : référence + IBAN/virement, ou consigne de paiement au salon. + notification à `shop_email`.
2. **Paiement validé** (à l'acheteur) : la carte virtuelle s'affiche dans l'e-mail, avec lien pour l'imprimer.

Sans `smtp_pass`, repli sur `mail()` (peu fiable). Les échecs d'envoi sont notés dans `data/mail.log`, et l'admin affiche une alerte si l'e-mail de validation n'est pas parti.

## Espace fidélité
- Client : `fidelite.php` — inscription (e-mail + mot de passe + consentement), connexion, mot de passe oublié par e-mail, solde de points, historique, échange de points contre un bon, suppression du compte.
- Admin : `admin/fidelite.php` (onglet « Fidélité → ») — créer/modifier un client, **ajouter une dépense** (1 € = 1 point, arrondi à l'euro inférieur), ajustement manuel (± points, raison obligatoire), créer/marquer « Appliqué »/annuler un bon, recherche par nom, e-mail, téléphone, n° de membre ou **code de bon**.
- Inscription sur le site : le client doit cliquer sur le lien reçu par e-mail (48 h) pour activer son compte ; sans cela il ne peut pas se connecter, et l'inscription est supprimée automatiquement après expiration (e-mail libéré). Les comptes créés par le salon sont activés via le lien d'invitation.
- Règle : 100 points = 10 % ; le client peut cumuler plusieurs tranches en un bon (200 pts = 20 %, …) jusqu'à `reward_max_tranches` (5 = 50 %). Bon valable 3 mois, une seule visite. Annuler un bon non utilisé rend les points.
- Réglages facultatifs dans `config.php` : `points_per_euro`, `points_per_reward`, `reward_percent`, `reward_max_tranches`, `voucher_validity_months`.
- Les clients créés au salon sans e-mail s'identifient par leur n° de membre (`FID-XXXXXX`) ; avec e-mail, ils reçoivent un lien d'activation (7 jours).

## Règles métier
- Commande web → statut `pending` (code secret généré mais non divulgué).
- « Paiement reçu » (admin) → `active`, validité `validity_months` mois (9 par défaut) à compter de la date d'achat, e-mail à l'acheteur avec le lien de la carte.
- Débit atomique : refusé si solde insuffisant, carte non active ou expirée. Tout est tracé dans `transactions`.
- Vente directe au salon : onglet « + Vente en boutique » → carte créée et activée immédiatement.
- Sauvegarde : copier régulièrement `data/giftcards.sqlite`.
