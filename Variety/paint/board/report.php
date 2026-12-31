<h1><?= $comment === null ? '글' : '댓글' ?> 신고</h1>
<p class="lead">
    <a href="/posts/<?= $e($post['id']) ?>"><?= $e($post['title']) ?></a><?php if ($comment !== null): ?>의 댓글:
    <?= $e(mb_strimwidth($comment['body'], 0, 120, '…')) ?><?php endif ?>
</p>
<form class="stack-form" method="post" action="/posts/<?= $e($post['id']) ?>/report" novalidate>
    <input type="hidden" name="_csrf" value="<?= $e($csrfToken) ?>">
    <?php if ($comment !== null): ?><input type="hidden" name="comment" value="<?= $e($comment['id']) ?>"><?php endif ?>
    <label for="reason">신고 이유</label>
    <textarea id="reason" name="reason" rows="4" maxlength="300" required
        <?php if (isset($errors['reason'])): ?>aria-invalid="true" aria-describedby="reason-error"<?php endif ?>><?= $e($reason) ?></textarea>
    <?php if (isset($errors['reason'])): ?><p class="field-error" id="reason-error"><?= $e($errors['reason']) ?></p><?php endif ?>
    <p class="hint">신고한 사람과 이유는 관리자만 볼 수 있습니다.</p>
    <div class="form-actions">
        <a href="/posts/<?= $e($post['id']) ?>">취소</a>
        <button type="submit">신고</button>
    </div>
</form>
