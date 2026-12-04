<?php
declare(strict_types=1);
require __DIR__ . '/lib/legal.php';
security_headers();
legal_head('Politique de confidentialité', 'Comment Montrouge Beauté collecte, utilise et protège vos données personnelles, et comment exercer vos droits.');
$mail = legal('email');
$loy = loy_enabled();
?>
  <h2>Responsable du traitement</h2>
  <p><?= h(legal('name')) ?> (enseigne <?= h(legal('brand')) ?>), <?= h(legal('seat')) ?>. Contact pour toute question ou demande : <a href="mailto:<?= h($mail) ?>"><?= h($mail) ?></a>.</p>

  <h2>Les données que nous collectons, pourquoi et combien de temps</h2>
  <div style="overflow-x:auto"><table class="lc-table legal-table">
    <thead><tr><th>Situation</th><th>Données</th><th>Finalité et base légale</th><th>Durée de conservation</th></tr></thead>
    <tbody>
      <tr><td><strong>Commande d'une carte cadeau</strong></td>
        <td>Nom et e-mail de l'acheteur, nom du destinataire, message, montant, adresse IP</td>
        <td>Traiter la commande, envoyer la carte, suivre le paiement et le solde (exécution du contrat). L'IP sert à limiter les abus (intérêt légitime).</td>
        <td>10 ans après l'achat (obligations comptables), puis suppression.</td></tr>
<?php if ($loy): ?>      <tr><td><strong>Compte fidélité</strong></td>
        <td>Nom, e-mail, téléphone (facultatif), mot de passe (conservé chiffré, jamais en clair), solde et historique de points, bons de réduction</td>
        <td>Gérer votre compte, vos points et vos bons ; vous écrire à ce sujet (votre consentement, donné à l'inscription). Un e-mail de confirmation est envoyé pour vérifier que l'adresse vous appartient.</td>
        <td>Inscription jamais confirmée par e-mail : supprimée au bout de 48 heures. Compte confirmé : tant qu'il est actif. Suppression à tout moment depuis votre espace, ou d'office après 3 ans sans activité.</td></tr>
      <tr><td><strong>Compte créé par le salon</strong></td>
        <td>Nom et, si vous les avez donnés, e-mail et téléphone ; points</td>
        <td>Même finalité, sur la base de votre accord donné au salon.</td>
        <td>Identique au compte fidélité.</td></tr>
<?php endif; ?>      <tr><td><strong>Connexion et sécurité</strong></td>
        <td>Adresse IP, nombre de tentatives de connexion</td>
        <td>Protéger les comptes contre les attaques (intérêt légitime).</td>
        <td>Quelques minutes à quelques heures.</td></tr>
      <tr><td><strong>E-mails</strong></td>
        <td>Adresse e-mail, contenu du message</td>
        <td>Confirmation d'adresse e-mail, confirmation de commande, carte cadeau, points gagnés, réinitialisation de mot de passe. Il s'agit uniquement de messages liés à votre commande ou à votre compte ; nous n'envoyons pas de publicité.</td>
        <td>Journal technique d'envoi limité aux erreurs, conservé le temps de les corriger.</td></tr>
    </tbody>
  </table></div>
  <p>Nous ne vendons ni ne louons vos données et ne les utilisons pas pour de la prospection commerciale.</p>

  <h2>Qui y a accès</h2>
  <ul>
    <li>Le personnel habilité du salon (administration protégée par identifiant et mot de passe).</li>
    <li>Nos prestataires techniques : l'hébergeur du site et de la messagerie (<?= h(legal('host')) ?>), situé en France, qui traite les données pour notre compte.</li>
    <li>Votre banque, pour les virements que vous effectuez vous-même ; nous ne recevons que les informations figurant sur le relevé.</li>
    <li>Les autorités, si la loi l'exige.</li>
  </ul>

  <h2>Cookies et services tiers</h2>
  <ul>
    <li><strong>Cookies : uniquement techniques.</strong> <?php if ($loy): ?>Un cookie de session est déposé si vous vous connectez à votre espace fidélité, pour vous garder connecté (supprimé à la fermeture du navigateur). Il est strictement nécessaire au service et ne demande donc pas de consentement. <?php endif; ?>Nous n'utilisons aucun cookie publicitaire ni outil de mesure d'audience.</li>
    <li><strong>Polices Google Fonts</strong> : le navigateur charge les polices depuis les serveurs de Google, qui reçoivent alors votre adresse IP.</li>
    <li><strong>Carte Google Maps</strong> (section contact de la page d'accueil) : intégrée depuis Google, qui peut déposer ses propres cookies et traiter des données conformément à sa propre politique.</li>
    <li><strong>Liens externes</strong> (Planity pour la réservation, Instagram, TikTok, Facebook) : ces sites appliquent leurs propres politiques dès que vous les ouvrez.</li>
  </ul>

  <h2>Vos droits</h2>
  <p>Vous pouvez à tout moment demander l'accès à vos données, leur rectification, leur effacement, la limitation ou l'opposition à leur traitement, et la portabilité de celles que vous nous avez fournies. Vous pouvez aussi retirer votre consentement.</p>
  <ul>
<?php if ($loy): ?>    <li>Pour supprimer votre compte fidélité : connectez-vous à votre <a href="fidelite.php">espace fidélité</a> (rubrique « Supprimer mon compte »).</li>
<?php endif; ?>    <li>Pour tout autre droit : écrivez à <a href="mailto:<?= h($mail) ?>"><?= h($mail) ?></a> ou parlez-en au salon. Nous répondons sous un mois, et pouvons vous demander de justifier de votre identité.</li>
    <li>Si vous estimez que vos droits ne sont pas respectés, vous pouvez introduire une réclamation auprès de la CNIL : <a href="https://www.cnil.fr/fr/plaintes" rel="noopener noreferrer">cnil.fr/fr/plaintes</a>.</li>
  </ul>
  <p>Certaines données liées à une commande (facturation, comptabilité) ne peuvent pas être effacées avant la fin des délais légaux de conservation.</p>

  <h2>Sécurité</h2>
  <p>Les mots de passe sont chiffrés, les échanges avec le site sont protégés (HTTPS), la base de données n'est pas accessible depuis internet et l'accès à l'administration est limité et protégé contre les tentatives répétées. Aucun système n'étant infaillible, nous vous informerions ainsi que la CNIL de toute violation de données dans les conditions prévues par la loi.</p>

<?php if ($loy): ?>  <h2>Mineurs</h2>
  <p>L'espace fidélité s'adresse aux personnes âgées d'au moins 15 ans. En dessous, l'accord d'un parent est nécessaire.</p>
<?php endif; ?>
  <h2>Modifications</h2>
  <p>Cette politique peut évoluer ; la date de mise à jour figure en haut de la page.</p>
<?php legal_foot();
