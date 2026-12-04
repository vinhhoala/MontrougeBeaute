<?php
declare(strict_types=1);
require __DIR__ . '/lib/legal.php';
security_headers();
legal_head('Mentions légales', 'Mentions légales du site montrouge-beaute.com : éditeur, hébergeur, propriété intellectuelle.');
$mail = legal('email');
$loy = loy_enabled();
?>
  <h2>Éditeur du site</h2>
  <p>
    Le site <strong>montrouge-beaute.com</strong> est édité par <strong><?= h(legal('name')) ?></strong>, exerçant sous l'enseigne <strong><?= h(legal('brand')) ?></strong>.<br>
    Forme juridique : <?= h(legal('form')) ?><br>
    <?php if (legal('capital')): ?>Capital social : <?= h(legal('capital')) ?><br><?php endif; ?>
    Siège social : <?= h(legal('seat')) ?><br>
    Salon : <?= h(legal('salon')) ?><br>
    SIREN : <?= h(legal('siren')) ?><br>
    <?php if (legal('rcs')): ?>Immatriculation : <?= h(legal('rcs')) ?><br><?php endif; ?>
    N° de TVA intracommunautaire : <?= h(legal('vat')) ?><br>
    <?php if (legal('director')): ?>Directeur de la publication : <?= h(legal('director')) ?><br><?php endif; ?>
    Contact : <a href="mailto:<?= h($mail) ?>"><?= h($mail) ?></a> · <a href="tel:+33<?= h(substr(preg_replace('/\D/', '', legal('phone')), 1)) ?>"><?= h(legal('phone')) ?></a>
  </p>

  <h2>Hébergement</h2>
  <p>Le site est hébergé par <?= h(legal('host')) ?> – <a href="<?= h(legal('host_site')) ?>" rel="noopener noreferrer"><?= h(legal('host_site')) ?></a>.</p>

  <h2>Propriété intellectuelle</h2>
  <p>L'ensemble des contenus du site (textes, photographies, réalisations, logo, graphisme, cartes cadeaux) est la propriété de <?= h(legal('name')) ?> ou utilisé avec l'autorisation de leurs titulaires. Toute reproduction, représentation ou réutilisation, totale ou partielle, sans autorisation écrite préalable est interdite.</p>

  <h2>Cartes cadeaux<?= $loy ? ' et programme de fidélité' : '' ?></h2>
  <ul>
    <li><strong>Carte cadeau</strong> : valable 9 mois à compter de la date d'achat, sur toutes les prestations du salon. Non remboursable, non échangeable contre des espèces, non rechargeable. Le solde est débité au salon à chaque utilisation. Une carte perdue ou expirée ne peut être ni remplacée ni remboursée.</li>
<?php if ($loy): ?>    <li><strong>Fidélité</strong> : 1 € dépensé au salon = 1 point. Chaque tranche de 100 points peut être échangée contre un bon de réduction de 10 % (cumulable par tranches dans la limite indiquée dans votre espace), valable sur une seule visite pendant la durée indiquée sur le bon. Les points n'ont pas de valeur monétaire et ne sont pas remboursables. Le salon peut corriger tout point attribué par erreur ou modifier le programme en prévenant les membres.</li>
<?php endif; ?>  </ul>

  <h2>Responsabilité</h2>
  <p>Nous nous efforçons de fournir des informations exactes et à jour (prestations, tarifs, horaires), sans garantie d'exhaustivité ; les tarifs et prestations en salon font foi. <?= h(legal('name')) ?> ne saurait être tenue responsable des interruptions du site ni du contenu des sites tiers vers lesquels il renvoie (Planity, Instagram, TikTok, Facebook, Google Maps).</p>

  <h2>Données personnelles</h2>
  <p>Le traitement de vos données est détaillé dans notre <a href="confidentialite.php">politique de confidentialité</a>.</p>

  <h2>Médiation de la consommation</h2>
  <p>En cas de litige, vous pouvez d'abord nous écrire à <a href="mailto:<?= h($mail) ?>"><?= h($mail) ?></a>. À défaut de solution amiable, vous pouvez saisir gratuitement un médiateur de la consommation (coordonnées à communiquer sur demande ou en salon), ou utiliser la plateforme européenne de règlement en ligne des litiges : <a href="https://ec.europa.eu/consumers/odr" rel="noopener noreferrer">ec.europa.eu/consumers/odr</a>.</p>

  <h2>Droit applicable</h2>
  <p>Le site et ses conditions sont soumis au droit français.</p>
<?php legal_foot();
