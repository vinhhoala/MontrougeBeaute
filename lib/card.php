<?php
/** Rend la carte cadeau (HTML). $c = ligne de la table cards. */
function render_card(array $c, bool $showBalance = true): string {
    $state = card_state($c);
    $to = $c['recipient_name'] !== '' ? 'Pour ' . h($c['recipient_name']) : '';
    $from = $c['buyer_name'] !== '' ? 'De la part de ' . h($c['buyer_name']) : '';
    ob_start(); ?>
<div class="gc <?= $state !== 'active' ? 'gc--' . h($state) : '' ?>">
  <div class="gc__deco gc__deco--1"></div><div class="gc__deco gc__deco--2"></div>
  <div class="gc__top">
    <div class="gc__brand">Montrouge Beauté</div>
    <div class="gc__kind">Carte cadeau</div>
  </div>
  <div class="gc__amount"><?= h(eur((int)$c['amount_cents'])) ?></div>
  <?php if ($showBalance && (int)$c['balance_cents'] !== (int)$c['amount_cents']): ?>
    <div class="gc__balance">Solde restant : <?= h(eur((int)$c['balance_cents'])) ?></div>
  <?php endif; ?>
  <div class="gc__msg">
    <?php if ($to): ?><div class="gc__to"><?= $to ?></div><?php endif; ?>
    <?php if ($c['message'] !== ''): ?><div class="gc__text">« <?= nl2br(h($c['message'])) ?> »</div><?php endif; ?>
    <?php if ($from): ?><div class="gc__from"><?= $from ?></div><?php endif; ?>
  </div>
  <div class="gc__bottom">
    <div>
      <div class="gc__label">Code</div>
      <div class="gc__code"><?= h($c['code']) ?></div>
    </div>
    <div class="gc__valid">
      <div class="gc__label">Valable jusqu'au</div>
      <div><?= h(fmt_date($c['expires_on'])) ?></div>
    </div>
  </div>
  <?php if ($state !== 'active'): ?><div class="gc__stamp"><?= h(STATE_LABELS[$state]) ?></div><?php endif; ?>
</div>
<?php return ob_get_clean();
}
