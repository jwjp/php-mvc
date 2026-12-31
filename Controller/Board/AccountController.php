<?php

namespace Controller\Board;

use Controller\AfterResponse;
use Controller\HttpException;
use Controller\Response;
use Model\Board\RateLimiter;
use Model\Board\UserModel;

/**
 * 내 정보: 이메일 인증과 변경, 비밀번호 변경, 탈퇴.
 */
class AccountController extends BoardController
{
    /** 인증 메일은 1분에 한 번만 다시 보냅니다. */
    private const RESEND_INTERVAL_SECONDS = 60;

    private const EXPIRED = [
        UserModel::VERIFY_EMAIL => '인증 링크가 만료되었거나 이미 사용되었습니다. 내 정보에서 인증 메일을 다시 받으세요.',
        UserModel::CHANGE_EMAIL => '이메일 변경 링크가 만료되었거나 이미 사용되었습니다. 내 정보에서 다시 요청하세요.',
    ];

    /** GET /account */
    public function show(): Response
    {
        Auth::require();
        return $this->page('account', '내 정보');
    }

    /** POST /account/password */
    public function changePassword(): Response
    {
        $user = Auth::require();
        $password = $this->text('password');
        $errors = UserModel::passwordErrors($password, $this->text('passwordConfirm'));

        [$status, $passwordErrors] = $this->checkCurrentPassword($user, 'currentPassword');
        if ($status !== 200 || $errors !== []) {
            return $this->page('account', '내 정보', ['errors' => $passwordErrors + $errors], $status === 200 ? 422 : $status);
        }

        $this->users()->changePassword($user['id'], $password);
        // session_version이 올라가 다른 기기는 로그아웃됩니다. 지금 세션은 새 값으로 다시 로그인합니다.
        Auth::login($this->users()->find($user['id']));
        return $this->redirectWith('/account', '비밀번호를 바꿨습니다. 다른 기기에서는 로그아웃되었습니다.');
    }

    /** POST /account/verify-email */
    public function resendVerification(): Response
    {
        $user = Auth::require();
        if ($user['email_verified_at'] !== null) {
            return $this->redirectWith('/account', '이미 인증한 이메일입니다.');
        }
        if ($this->users()->sentRecently($user['id'], UserModel::VERIFY_EMAIL, self::RESEND_INTERVAL_SECONDS)) {
            return $this->redirectWith('/account', '인증 메일은 1분에 한 번 보낼 수 있습니다. 잠시 뒤 다시 시도하세요.');
        }
        $this->sendVerificationMail($user);
        return $this->redirectWith('/account', $user['email'] . '으로 인증 메일을 다시 보냈습니다.');
    }

    /**
     * GET /verify-email?token=
     *
     * 메일 보안 검사가 링크를 미리 열어도 토큰이 쓰이지 않도록, 여기서는 확인 버튼만 보여 줍니다.
     */
    public function verifyEmailForm(): Response
    {
        return $this->confirmPage(UserModel::VERIFY_EMAIL, '이메일 인증', '버튼을 누르면 이메일 인증이 끝납니다.', '/verify-email', '이메일 인증');
    }

    /** POST /verify-email */
    public function verifyEmail(): Response
    {
        $userId = $this->users()->consumeToken(UserModel::VERIFY_EMAIL, $this->variables['token'] ?? null)
            ?? throw new HttpException(self::EXPIRED[UserModel::VERIFY_EMAIL], 400);
        $this->users()->markEmailVerified($userId);
        return $this->redirectWith(Auth::user() === null ? '/login' : '/', '이메일 인증을 마쳤습니다.');
    }

    /** POST /account/email */
    public function requestEmailChange(): Response
    {
        $user = Auth::require();
        $email = $this->text('email');
        $errors = [];
        if (($message = UserModel::emailError($email)) !== null) {
            $errors['email'] = $message;
        } elseif ($email === $user['email']) {
            $errors['email'] = '지금 쓰는 이메일과 같습니다.';
        }
        [$status, $passwordErrors] = $this->checkCurrentPassword($user, 'emailPassword');
        // 비밀번호가 맞을 때만 다른 회원이 쓰는 주소인지 알려 줍니다.
        if ($status === 200 && $errors === [] && $this->users()->findByEmail($email) !== null) {
            $errors['email'] = '이미 사용 중인 이메일입니다.';
        }
        if ($status !== 200 || $errors !== []) {
            return $this->page('account', '내 정보', [
                'newEmail' => $email, 'errors' => $passwordErrors + $errors,
            ], $status === 200 ? 422 : $status);
        }
        if ($this->users()->sentRecently($user['id'], UserModel::CHANGE_EMAIL, self::RESEND_INTERVAL_SECONDS)) {
            return $this->redirectWith('/account', '확인 메일은 1분에 한 번 보낼 수 있습니다. 잠시 뒤 다시 시도하세요.');
        }

        $token = $this->users()->issueToken($user['id'], UserModel::CHANGE_EMAIL, 60, $email);
        $mailer = new Mailer($this->environments);
        $mailer->send($email, '[PHP MVC 게시판] 이메일 변경 확인', implode("\n", [
            $user['display_name'] . '님, 이 주소로 이메일을 바꾸려면 아래 링크를 열고 버튼을 누르세요. 링크는 1시간 동안 한 번 쓸 수 있습니다.',
            $mailer->url('/account/email/confirm?token=' . $token),
            '',
            '요청한 적이 없다면 이 메일을 무시하세요. 아무것도 바뀌지 않습니다.',
        ]));
        return $this->redirectWith('/account', $email . '으로 확인 메일을 보냈습니다. 메일의 링크에서 확인하면 이메일이 바뀝니다.');
    }

    /** GET /account/email/confirm?token= */
    public function confirmEmailChangeForm(): Response
    {
        return $this->confirmPage(UserModel::CHANGE_EMAIL, '이메일 변경', '버튼을 누르면 이 메일을 받은 주소로 계정의 이메일이 바뀝니다.', '/account/email/confirm', '이메일 변경');
    }

    /** POST /account/email/confirm */
    public function confirmEmailChange(): Response
    {
        $result = $this->users()->confirmEmailChange($this->variables['token'] ?? null)
            ?? throw new HttpException(self::EXPIRED[UserModel::CHANGE_EMAIL], 400);
        if (!is_array($result)) {
            throw new HttpException('그사이 다른 회원이 이 이메일을 사용했습니다. 다른 주소로 다시 요청하세요.', 409);
        }
        ['user' => $user, 'previous' => $previous] = $result;
        // 계정을 빼앗긴 경우 알아챌 수 있도록 인증했던 이전 주소에 알립니다.
        if ($previous['email_verified_at'] !== null) {
            AfterResponse::run(fn () => (new Mailer($this->environments))->send(
                $previous['email'],
                '[PHP MVC 게시판] 이메일이 변경되었습니다',
                $user['display_name'] . "님 계정의 이메일이 다른 주소로 바뀌었습니다.\n\n직접 바꾸지 않았다면 사이트 관리자에게 알려 주세요."
            ));
        }
        return $this->redirectWith(Auth::user() === null ? '/login' : '/account', '이메일을 바꿨습니다.');
    }

    /** POST /account/delete */
    public function deleteAccount(): Response
    {
        $user = Auth::require();
        [$status, $errors] = $this->checkCurrentPassword($user, 'deletePassword');
        if ($status !== 200) {
            return $this->page('account', '내 정보', ['errors' => $errors], $status);
        }
        $this->users()->deactivate($user['id']);
        Auth::logout();
        return $this->redirectWith('/', '탈퇴했습니다. 이용해 주셔서 감사합니다.');
    }

    /**
     * 메일 링크로 연 확인 화면입니다. 토큰은 버튼을 눌러 보낸 POST에서만 사용합니다.
     */
    private function confirmPage(string $purpose, string $title, string $message, string $action, string $button): Response
    {
        $token = $this->text('token');
        if ($this->users()->tokenUser($purpose, $token) === null) {
            throw new HttpException(self::EXPIRED[$purpose], 400);
        }
        return $this->page('confirm', $title, ['message' => $message, 'action' => $action, 'button' => $button, 'token' => $token]);
    }

    /**
     * 현재 비밀번호를 확인합니다.
     * 로그인된 세션을 가로챈 사람이 비밀번호를 추측하지 못하도록 로그인과 같은 제한을 씁니다.
     *
     * @return array{int, array<string, string>} 응답 상태(맞으면 200)와 필드별 오류
     */
    private function checkCurrentPassword(array $user, string $field): array
    {
        $limiter = new RateLimiter($this->environments);
        $attempt = $limiter->attempt('login-id', $user['login_id'], 5, 15);
        if ($attempt === null) {
            return [429, [$field => '시도가 너무 많습니다. 15분 뒤에 다시 시도하세요.']];
        }
        if ($this->users()->verify($user['login_id'], $this->text($field)) === null) {
            return [422, [$field => '현재 비밀번호가 올바르지 않습니다.']];
        }
        $limiter->release($attempt);
        return [200, []];
    }
}
