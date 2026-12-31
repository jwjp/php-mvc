<?php $editing = $post !== null; ?>
<h1><?= $e($title) ?></h1>
<form class="stack-form" method="post" action="<?= $editing ? '/posts/' . $e($post['id']) : '/posts' ?>" enctype="multipart/form-data" novalidate>
    <input type="hidden" name="_csrf" value="<?= $e($csrfToken) ?>">
    <?php if ($editing): ?><input type="hidden" name="_method" value="PUT"><?php endif ?>
    <?php if (isset($errors['form'])): ?><p class="field-error" role="alert"><?= $e($errors['form']) ?></p><?php endif ?>

    <label for="post-title">제목</label>
    <input id="post-title" name="title" maxlength="100" required value="<?= $e($values['title']) ?>"
        <?php if (isset($errors['title'])): ?>aria-invalid="true" aria-describedby="post-title-error"<?php endif ?>>
    <?php if (isset($errors['title'])): ?><p class="field-error" id="post-title-error"><?= $e($errors['title']) ?></p><?php endif ?>

    <label for="post-body">본문</label>
    <textarea id="post-body" name="body" rows="14" maxlength="5000" required
        <?php if (isset($errors['body'])): ?>aria-invalid="true" aria-describedby="post-body-error"<?php endif ?>><?= $e($values['body']) ?></textarea>
    <?php if (isset($errors['body'])): ?><p class="field-error" id="post-body-error"><?= $e($errors['body']) ?></p><?php endif ?>

    <?php if ($attachments !== []): ?>
        <fieldset class="file-remove">
            <legend>첨부 파일 (선택하면 삭제)</legend>
            <?php foreach ($attachments as $file): ?>
                <label><input type="checkbox" name="removeFiles[]" value="<?= $e($file['id']) ?>"> <?= $e($file['original_name']) ?></label>
            <?php endforeach ?>
        </fieldset>
    <?php endif ?>

    <label for="post-files">파일 첨부</label>
    <input id="post-files" name="files[]" type="file" multiple accept="<?= $e($accept) ?>"
        aria-describedby="post-files-hint<?= isset($errors['files']) ? ' post-files-error' : '' ?>" <?php if (isset($errors['files'])): ?>aria-invalid="true"<?php endif ?>>
    <?php if (isset($errors['files'])): ?><p class="field-error" id="post-files-error"><?= $e($errors['files']) ?></p><?php endif ?>
    <p class="hint" id="post-files-hint"><?= $e($fileHint) ?><?php if ($errors !== []): ?> 파일은 다시 선택해야 합니다.<?php endif ?></p>

    <div class="form-actions">
        <a href="<?= $editing ? '/posts/' . $e($post['id']) : '/' ?>">취소</a>
        <button type="submit"><?= $editing ? '저장' : '등록' ?></button>
    </div>
</form>
