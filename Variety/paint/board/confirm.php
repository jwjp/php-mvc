<h1><?= $e($title) ?></h1>
<p class="lead"><?= $e($message) ?></p>
<form class="stack-form narrow" method="post" action="<?= $e($action) ?>">
    <input type="hidden" name="_csrf" value="<?= $e($csrfToken) ?>">
    <input type="hidden" name="token" value="<?= $e($token) ?>">
    <div class="form-actions start">
        <button type="submit"><?= $e($button) ?></button>
    </div>
</form>
