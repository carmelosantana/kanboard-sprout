<?php
// Plant fields for Add plant and Edit. $id prefixes control ids; $values and $errors come from a rejected submit.
$e = static fn ($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$text = static fn (string $key): string => is_scalar($values[$key] ?? null) ? (string)$values[$key] : '';
$invalid = static fn (string $key) => isset($errors[$key]) ? ' aria-invalid="true" aria-describedby="'.$id.'-'.$key.'-error"' : '';
$error = static fn (string $key) => isset($errors[$key])
    ? '<span class="sprout-error" id="'.$id.'-'.$key.'-error">'.$e($errors[$key]).'</span>' : '';
$carer = $text('carer');
?>
<label for="<?= $id ?>-name">Name
    <input id="<?= $id ?>-name" name="name" maxlength="100" required value="<?= $e($text('name')) ?>"<?= $invalid('name') ?> placeholder="Monstera by the window">
    <?= $error('name') ?>
</label>
<label for="<?= $id ?>-room">Room <small>optional</small>
    <input id="<?= $id ?>-room" name="room" maxlength="60" list="<?= $id ?>-rooms" value="<?= $e($text('room')) ?>"<?= $invalid('room') ?> placeholder="Living room">
    <datalist id="<?= $id ?>-rooms"><?php foreach ($rooms as $room): ?><option value="<?= $e($room) ?>"></option><?php endforeach ?></datalist>
    <?= $error('room') ?>
</label>
<label for="<?= $id ?>-water">Water every <small>days</small>
    <input id="<?= $id ?>-water" name="water_every" type="number" inputmode="numeric" min="1" max="365" required value="<?= $e($text('water_every') !== '' ? $text('water_every') : '7') ?>"<?= $invalid('water_every') ?>>
    <?= $error('water_every') ?>
</label>
<label for="<?= $id ?>-feed">Feed every <small>days, optional</small>
    <input id="<?= $id ?>-feed" name="feed_every" type="number" inputmode="numeric" min="1" max="365" value="<?= $e($text('feed_every')) ?>"<?= $invalid('feed_every') ?>>
    <?= $error('feed_every') ?>
</label>
<label for="<?= $id ?>-carer">Looked after by
    <select id="<?= $id ?>-carer" name="carer"<?= $invalid('carer') ?>>
        <option value="">Everyone (shared)</option>
        <?php foreach ($people as $uid => $name): ?>
            <option value="<?= (int)$uid ?>"<?= (string)$uid === $carer ? ' selected' : '' ?>><?= $e($name) ?></option>
        <?php endforeach ?>
    </select>
    <?= $error('carer') ?>
</label>
<label class="sprout-span" for="<?= $id ?>-notes">Notes <small>optional</small>
    <textarea id="<?= $id ?>-notes" name="notes" maxlength="2000" rows="2"<?= $invalid('notes') ?>><?= $e($text('notes')) ?></textarea>
    <?= $error('notes') ?>
</label>
