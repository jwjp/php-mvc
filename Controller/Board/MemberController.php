<?php

namespace Controller\Board;

use Controller\HttpException;
use Controller\Response;

/**
 * 관리자의 회원 관리. 글과 댓글을 쓰지 못하게 정지하고 해제합니다.
 */
class MemberController extends BoardController
{
    /** GET /admin/members */
    public function index(): Response
    {
        Auth::requireAdmin();
        $query = mb_substr(trim(mb_scrub($this->text('q'), 'UTF-8')), 0, 30);
        return $this->page('members', '회원 관리', ['query' => $query, 'members' => $this->users()->members($query)]);
    }

    /** PUT /admin/members/{memberId}/suspension */
    public function suspend(): Response
    {
        return $this->setSuspended(true);
    }

    /** DELETE /admin/members/{memberId}/suspension */
    public function unsuspend(): Response
    {
        return $this->setSuspended(false);
    }

    private function setSuspended(bool $suspended): Response
    {
        Auth::requireAdmin();
        $member = $this->users()->find($this->idParameter('memberId'))
            ?? throw new HttpException('요청한 회원을 찾을 수 없습니다.', 404);
        if (!$this->users()->setSuspended($member['id'], $suspended)) {
            throw new HttpException('관리자는 정지할 수 없습니다.', 409);
        }
        return $this->redirectWith(
            '/admin/members?q=' . rawurlencode($member['login_id']),
            $member['display_name'] . ($suspended ? '님을 정지했습니다.' : '님의 정지를 풀었습니다.')
        );
    }
}
