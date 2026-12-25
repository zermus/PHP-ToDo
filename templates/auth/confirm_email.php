<?php use App\Csrf; ?>
<div class="container">
    <p>Confirm that you want to verify this email address.</p>
    <form method="post" action="<?= e(url($path)) ?>">
        <?= Csrf::field() ?>
        <input type="hidden" name="token" value="<?= e($token) ?>">
        <button type="submit" class="btn">Confirm Email</button>
    </form>
</div>
