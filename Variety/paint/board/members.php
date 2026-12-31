<h1>회원 관리</h1>
<p class="lead">정지하면 글과 댓글을 쓰거나 고칠 수 없습니다. 이미 쓴 글은 남습니다.</p>
<form class="search" method="get" action="/admin/members" role="search">
    <input name="q" type="search" maxlength="30" value="<?= $e($query) ?>" placeholder="아이디나 이름" aria-label="회원 검색">
    <button type="submit">검색</button>
    <?php if ($query !== ''): ?><a href="/admin/members">전체 보기</a><?php endif ?>
</form>
<?php if ($members === []): ?>
    <p class="empty">회원을 찾지 못했습니다.</p>
<?php else: ?>
    <ul class="post-list">
        <?php foreach ($members as $member): ?>
            <li>
                <span><?= $e($member['display_name']) ?> <span class="muted"><?= $e($member['login_id']) ?></span></span>
                <?php if ($member['role'] === 'admin'): ?><span class="badge">관리자</span><?php endif ?>
                <?php if ($member['suspended_at'] !== null): ?><span class="badge warn">정지됨</span><?php endif ?>
                <?php if ($member['role'] !== 'admin'): ?>
                    <form class="row-action" method="post" action="/admin/members/<?= $e($member['id']) ?>/suspension"
                        data-confirm="<?= $e($member['display_name']) ?>님<?= $member['suspended_at'] === null ? '을 정지할까요?' : '의 정지를 풀까요?' ?>">
                        <input type="hidden" name="_csrf" value="<?= $e($csrfToken) ?>">
                        <input type="hidden" name="_method" value="<?= $member['suspended_at'] === null ? 'PUT' : 'DELETE' ?>">
                        <button type="submit" class="link<?= $member['suspended_at'] === null ? ' danger' : '' ?>"
                            aria-label="<?= $e($member['login_id']) ?> <?= $member['suspended_at'] === null ? '정지' : '정지 해제' ?>"><?= $member['suspended_at'] === null ? '정지' : '정지 해제' ?></button>
                    </form>
                <?php endif ?>
            </li>
        <?php endforeach ?>
    </ul>
    <p class="hint">정지한 회원과 최근 가입한 회원부터 50명까지 보여 줍니다. 나머지는 검색하세요.</p>
<?php endif ?>
