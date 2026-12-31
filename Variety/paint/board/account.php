<?php
$field = static function (string $name) use ($errors, $e): string {
    return isset($errors[$name]) ? 'aria-invalid="true" aria-describedby="' . $e($name) . '-error"' : '';
};
$error = static function (string $name) use ($errors, $e): string {
    return isset($errors[$name]) ? '<p class="field-error" id="' . $e($name) . '-error">' . $e($errors[$name]) . '</p>' : '';
};
?>
<h1>내 정보</h1>
<dl class="account-info">
    <dt>아이디</dt>
    <dd><?= $e($currentUser['login_id']) ?></dd>
    <dt>이름</dt>
    <dd><?= $e($currentUser['display_name']) ?></dd>
    <dt>이메일</dt>
    <dd>
        <?= $e($currentUser['email']) ?>
        <?php if ($currentUser['email_verified_at'] !== null): ?>
            <span class="badge">인증됨</span>
        <?php else: ?>
            <span class="badge warn">인증 전</span>
            <form method="post" action="/account/verify-email" class="inline-form">
                <input type="hidden" name="_csrf" value="<?= $e($csrfToken) ?>">
                <button type="submit" class="link">인증 메일 다시 보내기</button>
            </form>
        <?php endif ?>
    </dd>
    <?php if ($currentUser['suspended_at'] !== null): ?>
        <dt>상태</dt>
        <dd><span class="badge warn">정지됨</span> 글과 댓글을 쓰거나 고칠 수 없습니다.</dd>
    <?php endif ?>
    <?php if ($currentUser['role'] === 'admin'): ?>
        <dt>역할</dt>
        <dd>관리자 <a href="/admin/members">회원 관리</a> <a href="/admin/reports">신고</a></dd>
    <?php endif ?>
</dl>

<h2 class="section-title">비밀번호 변경</h2>
<form class="stack-form narrow" method="post" action="/account/password" novalidate>
    <input type="hidden" name="_csrf" value="<?= $e($csrfToken) ?>">

    <label for="currentPassword">현재 비밀번호</label>
    <input id="currentPassword" name="currentPassword" type="password" autocomplete="current-password" required <?= $field('currentPassword') ?>>
    <?= $error('currentPassword') ?>

    <label for="password">새 비밀번호</label>
    <input id="password" name="password" type="password" autocomplete="new-password" required minlength="8" <?= $field('password') ?>>
    <?= $error('password') ?>
    <p class="hint">8자 이상. 바꾸면 다른 기기에서는 로그아웃됩니다.</p>

    <label for="passwordConfirm">새 비밀번호 확인</label>
    <input id="passwordConfirm" name="passwordConfirm" type="password" autocomplete="new-password" required <?= $field('passwordConfirm') ?>>
    <?= $error('passwordConfirm') ?>

    <div class="form-actions">
        <button type="submit">비밀번호 변경</button>
    </div>
</form>

<h2 class="section-title">이메일 변경</h2>
<form class="stack-form narrow" method="post" action="/account/email" novalidate>
    <input type="hidden" name="_csrf" value="<?= $e($csrfToken) ?>">

    <label for="email">새 이메일</label>
    <input id="email" name="email" type="email" autocomplete="email" required maxlength="254" value="<?= $e($newEmail ?? '') ?>" <?= $field('email') ?>>
    <?= $error('email') ?>
    <p class="hint">새 주소로 보낸 메일의 링크에서 확인하면 바뀝니다.</p>

    <label for="emailPassword">현재 비밀번호</label>
    <input id="emailPassword" name="emailPassword" type="password" autocomplete="current-password" required <?= $field('emailPassword') ?>>
    <?= $error('emailPassword') ?>

    <div class="form-actions">
        <button type="submit">확인 메일 받기</button>
    </div>
</form>

<h2 class="section-title">탈퇴</h2>
<p class="lead">아이디, 이름, 이메일을 지웁니다. 쓴 글과 댓글은 "탈퇴한 회원"의 글로 남으므로, 지우고 싶은 글은 먼저 삭제하세요. 되돌릴 수 없습니다.</p>
<form class="stack-form narrow" method="post" action="/account/delete" data-confirm="정말 탈퇴할까요? 되돌릴 수 없습니다." novalidate>
    <input type="hidden" name="_csrf" value="<?= $e($csrfToken) ?>">

    <label for="deletePassword">현재 비밀번호</label>
    <input id="deletePassword" name="deletePassword" type="password" autocomplete="current-password" required <?= $field('deletePassword') ?>>
    <?= $error('deletePassword') ?>

    <div class="form-actions">
        <button type="submit" class="danger-button">탈퇴</button>
    </div>
</form>
