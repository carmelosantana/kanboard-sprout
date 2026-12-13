<?php if ($this->user->hasAccess('SproutController', 'index')): ?>
<li><?= $this->url->icon('leaf', t('Sprout'), 'SproutController', 'index', ['plugin' => 'Sprout']) ?></li>
<?php endif ?>
