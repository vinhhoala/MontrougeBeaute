<?php
// Copier en config.php (jamais commité) et remplir.
return [
    // Mot de passe admin — générer le hash avec :
    //   php -r "echo password_hash('VOTRE_MOT_DE_PASSE', PASSWORD_DEFAULT), PHP_EOL;"
    'admin_user'          => 'admin',
    'admin_password_hash' => '',

    'site_url'   => 'https://montrouge-beaute.com',
    'shop_email' => 'montrougebeaute@gmail.com', // reçoit les notifications de commande
    'mail_from'  => 'contact@montrouge-beaute.com',

    // Envoi SMTP (SSL, port 465) avec la boîte mail du domaine créée dans le panel d'hébergement.
    // Laisser smtp_pass vide = repli sur mail() PHP (moins fiable, risque de spam).
    'smtp_host' => 'mail.montrouge-beaute.com',
    'smtp_port' => 465,
    'smtp_user' => 'contact@montrouge-beaute.com',
    'smtp_pass' => '',

    // Coordonnées bancaires affichées au client pour le virement
    'iban'         => 'FR76 XXXX XXXX XXXX XXXX XXXX XXX',
    'bic'          => 'XXXXXXXX',
    'account_name' => 'SAS MAISON LAPHAM',

    'shop_address' => 'Montrouge Beauté, 57 Rue Gabriel Péri, 92120 Montrouge',
    'loyalty_enabled' => false,     // espace fidélité masqué ; mettre true pour l'ouvrir (site, admin, pages légales)
    'validity_months' => 9,         // durée de validité à partir de la date d'achat (création de la commande)
    'min_amount' => 20,             // en euros
    'max_amount' => 500,
    'presets'    => [30, 50, 80, 100],
];
