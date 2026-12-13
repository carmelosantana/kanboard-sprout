<?php
use Kanboard\Plugin\Sprout\Model\Days;
use Kanboard\Plugin\Sprout\Model\Garden;

// One plant on the garden page: name, status, who cared last, who looks after it, and one-tap care buttons.
$e = static fn ($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$careUrl = $this->url->href('SproutController', 'care', ['plugin' => 'Sprout', 'project_id' => $plant['project_id']]);
$status = static function (string $label, array $k) use ($today): string {
    return match (true) {
        $k['overdue'] > 0 => $label.' '.$k['overdue'].($k['overdue'] === 1 ? ' day' : ' days').' late',
        $k['overdue'] === 0 => $label.' today',
        default => $label.' '.Days::relative($k['due'], $today).' · '.Days::short($k['due']),
    };
};
$last = $plant['water']['last_day'] !== null
    ? 'Watered '.Days::relative($plant['water']['last_day'], $today).' by '.($plant['water']['last_by'] ?? 'a former member')
    : 'No watering logged yet';
$kinds = ['water' => true, 'feed' => $plant['feed'] !== null && $plant['feed']['overdue'] >= 0];
?>
<li class="sprout-plant<?= $plant['needs'] ? ' is-due' : '' ?><?= $plant['mine'] ? ' is-mine' : '' ?>" id="plant-<?= $plant['id'] ?>">
    <div class="sprout-plant-main">
        <a class="sprout-plant-name" href="<?= $this->url->href('SproutController', 'plant', ['plugin' => 'Sprout', 'project_id' => $plant['project_id'], 'plant_id' => $plant['id']]) ?>"><?= $e($plant['name']) ?></a>
        <span class="sprout-status">
            <span class="<?= $plant['water']['overdue'] > 0 ? 'sprout-late' : '' ?>"><?= $e($status('Water', $plant['water'])) ?></span>
            <?php if ($plant['feed']): ?> · <span class="<?= $plant['feed']['overdue'] > 0 ? 'sprout-late' : '' ?>"><?= $e($status('Feed', $plant['feed'])) ?></span><?php endif ?>
        </span>
        <span class="sprout-meta"><?= $e($last) ?>
            <?php if ($plant['cover']): ?><span class="sprout-pill sprout-pill-accent"><?= $e($plant['cover']['name']) ?> covering</span>
            <?php elseif ($plant['carer']): ?><span class="sprout-pill"><?= $e($plant['carer']['name']) ?></span><?php endif ?>
        </span>
    </div>
    <?php if ($plant['can']['tend']): ?>
        <div class="sprout-actions">
            <?php foreach (array_keys(array_filter($kinds)) as $kind): $due = $plant[$kind]['overdue'] >= 0; ?>
                <form method="post" action="<?= $careUrl ?>">
                    <?= $this->form->csrf() ?>
                    <input type="hidden" name="operation" value="log">
                    <input type="hidden" name="plant_id" value="<?= $plant['id'] ?>">
                    <input type="hidden" name="kind" value="<?= $kind ?>">
                    <input type="hidden" name="seen" value="<?= (int)$plant['seen'][$kind] ?>">
                    <button type="submit" class="sprout-care sprout-care-<?= $kind ?><?= $due ? ' is-due' : '' ?>" aria-label="<?= $e(Garden::KINDS[$kind][0].' '.$plant['name']) ?>">
                        <i class="fa fa-<?= $kind === 'water' ? 'tint' : 'flask' ?>" aria-hidden="true"></i> <?= Garden::KINDS[$kind][0] ?>
                    </button>
                </form>
            <?php endforeach ?>
        </div>
    <?php endif ?>
</li>
