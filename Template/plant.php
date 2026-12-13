<?php
use Kanboard\Plugin\Sprout\Model\Days;
use Kanboard\Plugin\Sprout\Model\Garden;

$e = static fn ($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$base = ['plugin' => 'Sprout', 'project_id' => $projectId];
$url = fn (string $action, array $extra = []) => $this->url->href('SproutController', $action, $extra + $base);
$csrf = $this->form->csrf();
$tend = $plant['can']['tend'] && !$plant['archived'];
$every = static fn (int $n): string => $n === 1 ? 'every day' : 'every '.$n.' days';
$hidden = static function (array $fields) use ($e): string {
    $html = '';
    foreach ($fields as $name => $value) {
        $html .= '<input type="hidden" name="'.$e($name).'" value="'.$e($value).'">';
    }
    return $html;
};
?>
<div class="sprout sprout-plant-page" id="sprout">
    <a class="sprout-back" href="<?= $url('index', $plant['archived'] ? ['view' => 'archived'] : []) ?>#plant-<?= $plant['id'] ?>">← <?= $e($projectName ?: 'Garden') ?></a>
    <div class="sprout-plant-head">
        <h1><?= $e($plant['name']) ?></h1>
        <p class="sprout-meta">
            <?= $e($plant['room'] !== '' ? $plant['room'] : 'No room') ?> ·
            water <?= $every($plant['water']['every']) ?><?= $plant['feed'] ? ' · feed '.$every($plant['feed']['every']) : '' ?> ·
            <?php if ($plant['cover']): ?><span class="sprout-pill sprout-pill-accent"><?= $e($plant['cover']['name'].' covering until '.Days::short($plant['cover']['until'])) ?></span>
            <?php elseif ($plant['carer']): ?>looked after by <?= $e($plant['carer']['name']) ?>
            <?php else: ?>shared<?php endif ?>
        </p>
        <?php if ($plant['notes'] !== ''): ?><p class="sprout-note"><?= $e($plant['notes']) ?></p><?php endif ?>
    </div>

    <?php if ($undo): ?>
        <div class="sprout-callout" role="status">
            <span><?= $e(($undo['kind'] === 'water' ? 'Watered ' : 'Fed ').$plant['name'].'.') ?></span>
            <form method="post" action="<?= $url('care') ?>">
                <?= $csrf ?><?= $hidden(['operation' => 'remove', 'care_id' => $undo['id'], 'plant_id' => $plant['id'], 'back' => 'plant']) ?>
                <button type="submit" class="sprout-link">Undo</button>
            </form>
        </div>
    <?php endif ?>

    <?php if ($plant['archived']): ?>
        <section class="sprout-banner sprout-banner-muted" aria-label="Archived">
            <p><strong>This plant is archived.</strong> Its history is kept and no care can be logged.</p>
            <?php if ($plant['can']['tend']): ?>
                <div class="sprout-line">
                    <form method="post" class="sprout-inline" action="<?= $url('update') ?>">
                        <?= $csrf ?><?= $hidden(['operation' => 'restore', 'plant_id' => $plant['id']]) ?>
                        <button type="submit" class="btn">Restore</button>
                    </form>
                    <?php if ($plant['can']['delete']): ?>
                        <details class="sprout-confirm">
                            <summary>Delete plant</summary>
                            <p>Deletes the plant and its whole care history. Trip tasks already on the board keep their text.</p>
                            <form method="post" action="<?= $url('update') ?>">
                                <?= $csrf ?><?= $hidden(['operation' => 'delete', 'plant_id' => $plant['id'], 'revision' => $plant['revision']]) ?>
                                <button type="submit" class="btn btn-red">Delete permanently</button>
                            </form>
                        </details>
                    <?php endif ?>
                </div>
            <?php endif ?>
        </section>
    <?php endif ?>

    <section class="sprout-panel sprout-care-panel" id="sprout-care" aria-label="Care">
        <?php foreach (['water', 'feed'] as $kind): $k = $plant[$kind]; if (!$k) continue; [$label, $verb] = Garden::KINDS[$kind]; ?>
            <div class="sprout-care-row<?= !$plant['archived'] && $k['overdue'] >= 0 ? ' is-due' : '' ?>">
                <div>
                    <strong><?= $e(match (true) {
                        $k['overdue'] > 0 => $label.' '.$k['overdue'].($k['overdue'] === 1 ? ' day' : ' days').' late',
                        $k['overdue'] === 0 => $label.' today',
                        default => $label.' '.Days::relative($k['due'], $today).' · '.Days::short($k['due']),
                    }) ?></strong>
                    <span class="sprout-meta"><?= $e($k['last_day'] !== null
                        ? ucfirst($verb).' '.Days::relative($k['last_day'], $today).' ('.Days::short($k['last_day']).') by '.($k['last_by'] ?? 'a former member')
                        : 'Not '.$verb.' in Sprout yet') ?></span>
                </div>
                <?php if ($tend): ?>
                    <form method="post" action="<?= $url('care') ?>">
                        <?= $csrf ?><?= $hidden(['operation' => 'log', 'plant_id' => $plant['id'], 'kind' => $kind, 'seen' => $plant['seen'][$kind], 'back' => 'plant']) ?>
                        <button type="submit" class="sprout-care sprout-care-<?= $kind ?><?= $k['overdue'] >= 0 ? ' is-due' : '' ?>" aria-label="<?= $e($label.' '.$plant['name']) ?>">
                            <i class="fa fa-<?= $kind === 'water' ? 'tint' : 'flask' ?>" aria-hidden="true"></i> <?= $label ?></button>
                    </form>
                <?php endif ?>
            </div>
        <?php endforeach ?>
        <?php if ($tend): ?>
            <details class="sprout-earlier">
                <summary>Cared for it on an earlier day?</summary>
                <form method="post" class="sprout-line" action="<?= $url('care') ?>">
                    <?= $csrf ?><?= $hidden(['operation' => 'earlier', 'plant_id' => $plant['id'], 'back' => 'plant']) ?>
                    <label for="sprout-earlier-kind">Care
                        <select id="sprout-earlier-kind" name="kind">
                            <option value="water">Watered</option>
                            <?php if ($plant['feed']): ?><option value="feed">Fed</option><?php endif ?>
                        </select>
                    </label>
                    <label for="sprout-earlier-day">Day
                        <input id="sprout-earlier-day" type="date" name="day" required max="<?= $e($today) ?>" min="<?= $e(Days::add($today, -Garden::EARLIEST)) ?>" value="<?= $e(Days::add($today, -1)) ?>">
                    </label>
                    <button type="submit" class="btn">Log it</button>
                </form>
            </details>
        <?php endif ?>
        <p class="sprout-hint">Garden days follow <?= $e($zone) ?>. The next date counts from the latest care logged.</p>
    </section>

    <section class="sprout-panel" id="sprout-history" aria-labelledby="sprout-history-title">
        <h2 id="sprout-history-title">Care history</h2>
        <?php if (!$history): ?><p class="sprout-hint">Nothing logged yet.</p><?php endif ?>
        <ul class="sprout-history">
            <?php foreach ($history as $entry): ?>
                <li>
                    <span><strong><?= $e(Days::short($entry['day'], true)) ?></strong> · <?= $e(ucfirst(Garden::KINDS[$entry['kind']][1] ?? $entry['kind'])) ?> by <?= $e($entry['name'] ?? 'a former member') ?></span>
                    <?php if ($entry['can_remove']): ?>
                        <form method="post" class="sprout-inline" action="<?= $url('care') ?>">
                            <?= $csrf ?><?= $hidden(['operation' => 'remove', 'care_id' => $entry['id'], 'plant_id' => $plant['id'], 'back' => 'plant']) ?>
                            <button type="submit" class="sprout-link sprout-quiet" aria-label="<?= $e('Remove the entry of '.Days::short($entry['day'], true)) ?>">Remove</button>
                        </form>
                    <?php endif ?>
                </li>
            <?php endforeach ?>
        </ul>
        <?php if ($offset || $more): ?>
            <nav class="sprout-line sprout-pager" aria-label="More history">
                <?php if ($offset): ?><a href="<?= $url('plant', ['plant_id' => $plant['id'], 'offset' => max(0, $offset - $pageSize)]) ?>#sprout-history">← Newer</a><?php endif ?>
                <?php if ($more): ?><a href="<?= $url('plant', ['plant_id' => $plant['id'], 'offset' => $offset + $pageSize]) ?>#sprout-history">Older →</a><?php endif ?>
            </nav>
        <?php endif ?>
    </section>

    <?php if ($tend): ?>
        <details class="sprout-panel sprout-edit"<?= $edit ? ' open' : '' ?>>
            <summary>Edit plant</summary>
            <?php if ($edit): ?>
                <p class="sprout-alert" role="alert"><?= $e($edit['errors']['stale'] ?? $edit['errors']['form'] ?? 'Not saved. Check the marked fields.') ?></p>
            <?php endif ?>
            <form method="post" class="sprout-form" action="<?= $url('update') ?>">
                <?= $csrf ?><?= $hidden(['operation' => 'edit', 'plant_id' => $plant['id'], 'revision' => $edit['revision'] ?? $plant['revision']]) ?>
                <?php
                $people = $tenders;
                if ($plant['carer_id'] !== null && !isset($people[$plant['carer_id']])) {
                    $people[$plant['carer_id']] = 'A former member';
                }
                ?>
                <?= $this->render('Sprout:form', ['id' => 'sprout-edit', 'rooms' => $rooms, 'people' => $people,
                    'errors' => $edit['errors'] ?? [],
                    'values' => $edit['values'] ?? ['name' => $plant['name'], 'room' => $plant['room'],
                        'water_every' => (string)$plant['water']['every'], 'feed_every' => $plant['feed'] ? (string)$plant['feed']['every'] : '',
                        'carer' => $plant['carer_id'] === null ? '' : (string)$plant['carer_id'], 'notes' => $plant['notes']]]) ?>
                <div class="sprout-span"><button type="submit" class="btn btn-blue">Save plant</button></div>
            </form>
            <div class="sprout-line sprout-danger">
                <form method="post" class="sprout-inline" action="<?= $url('update') ?>">
                    <?= $csrf ?><?= $hidden(['operation' => 'archive', 'plant_id' => $plant['id']]) ?>
                    <button type="submit" class="btn">Archive plant</button>
                </form>
                <small>Takes it off the lists and keeps its history. Undo is offered right after.</small>
            </div>
        </details>
    <?php endif ?>
</div>
