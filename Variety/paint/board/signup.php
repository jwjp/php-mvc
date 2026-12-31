<?php
$field = static function (string $name) use ($errors, $e): string {
    return isset($errors[$name]) ? 'aria-invalid="true" aria-describedby="' . $e($name) . '-error"' : '';
};
$error = static function (string $name) use ($errors, $e): string {
    return isset($errors[$name]) ? '<p class="field-error" id="' . $e($name) . '-error">' . $e($errors[$name]) . '</p>' : '';
};
?>
<h1>회원 가입</h1>
<form class="stack-form narrow" method="post" action="/signup" novalidate>
    <input type="hidden" name="_csrf" value="<?= $e($csrfToken) ?>">
    <?php if (isset($errors['form'])): ?><p class="field-error" role="alert"><?= $e($errors['form']) ?></p><?php endif ?>

    <div class="trap" aria-hidden="true">
        <label for="website">비워 두세요</label>
        <input id="website" name="website" tabindex="-1" autocomplete="off">
    </div>

    <label for="loginId">아이디</label>
    <input id="loginId" name="loginId" autocomplete="username" required maxlength="30" value="<?= $e($values['loginId']) ?>" <?= $field('loginId') ?>>
    <?= $error('loginId') ?>
    <p class="hint">영문 소문자, 숫자, 밑줄 4~30자</p>

    <label for="displayName">이름</label>
    <input id="displayName" name="displayName" autocomplete="nickname" required maxlength="30" value="<?= $e($values['displayName']) ?>" <?= $field('displayName') ?>>
    <?= $error('displayName') ?>

    <label for="email">이메일</label>
    <input id="email" name="email" type="email" autocomplete="email" required maxlength="254" value="<?= $e($values['email']) ?>" <?= $field('email') ?>>
    <?= $error('email') ?>
    <p class="hint">인증 메일을 보냅니다. 인증을 마치면 글과 댓글을 쓸 수 있습니다.</p>

    <label for="password">비밀번호</label>
    <input id="password" name="password" type="password" autocomplete="new-password" required minlength="8" <?= $field('password') ?>>
    <?= $error('password') ?>
    <p class="hint">8자 이상</p>

    <label for="passwordConfirm">비밀번호 확인</label>
    <input id="passwordConfirm" name="passwordConfirm" type="password" autocomplete="new-password" required <?= $field('passwordConfirm') ?>>
    <?= $error('passwordConfirm') ?>

    <?php if ($siteKey !== null): ?>
        <div class="human-check cf-turnstile" data-sitekey="<?= $e($siteKey) ?>"></div>
        <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
        <noscript><p class="field-error">가입하려면 JavaScript를 켜 주세요. 자동 가입을 막는 데 씁니다.</p></noscript>
    <?php endif ?>
    <p class="hint">가입하면 <a href="/privacy">개인정보 처리방침</a>에 적힌 대로 정보를 처리합니다.</p>

    <div class="form-actions">
        <a href="/login">이미 회원인가요?</a>
        <button type="submit">가입</button>
    </div>
</form>
