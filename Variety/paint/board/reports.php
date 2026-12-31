<h1>신고 <span class="muted"><?= $e($openReports) ?></span></h1>
<p class="lead">글이나 댓글을 삭제하면 목록에서 빠집니다. 문제가 없으면 처리 완료를 누르세요.</p>
<?php if ($reports === []): ?>
    <p class="empty">처리할 신고가 없습니다.</p>
<?php else: ?>
    <ol class="comment-list">
        <?php foreach ($reports as $report): ?>
            <li>
                <a href="/posts/<?= $e($report['post_id']) ?><?= (int) $report['comment_id'] === 0 ? '' : '#comment-' . $e($report['comment_id']) ?>"><?= $e($report['title']) ?></a>
                <?php if ($report['comment'] !== null): ?><p class="comment-body muted">댓글: <?= $e(mb_strimwidth($report['comment'], 0, 120, '…')) ?></p><?php endif ?>
                <p class="comment-body"><?= nl2br($e($report['reason']), false) ?></p>
                <p class="post-meta">신고 <?= $e($report['reporter']) ?> · 작성 <?= $e($report['author']) ?> · <time datetime="<?= $e($report['created_at']) ?>"><?= $e(substr($report['created_at'], 0, 16)) ?></time></p>
                <a href="/admin/members?q=<?= $e(rawurlencode($report['author'])) ?>">작성자 관리</a>
                <form method="post" action="/admin/reports/<?= $e($report['id']) ?>">
                    <input type="hidden" name="_csrf" value="<?= $e($csrfToken) ?>">
                    <input type="hidden" name="_method" value="PUT">
                    <button type="submit" class="link">처리 완료</button>
                </form>
            </li>
        <?php endforeach ?>
    </ol>
<?php endif ?>
