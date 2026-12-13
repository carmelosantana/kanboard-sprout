<?php if (!empty($project['id']) && $this->app->sproutGarden->allowed((int)$project['id'], 'view')): ?>
<li <?= $this->app->checkMenuSelection('SproutController') ?>>
    <?= $this->url->icon('leaf', t('Sprout'), 'SproutController', 'index', ['plugin' => 'Sprout', 'project_id' => $project['id']], false, 'view-sprout', t('Plant care for this project')) ?>
</li>
<?php endif ?>
