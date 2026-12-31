<?php

namespace Controller\Board;

/**
 * 가입 화면의 봇 차단.
 *
 * 사람에게 보이지 않는 입력칸은 항상 확인합니다. 단순한 봇은 모든 칸을 채웁니다.
 * TURNSTILE 설정을 넣으면 Cloudflare Turnstile도 함께 확인합니다. 이때 가입 화면에는 JavaScript가 필요합니다.
 */
final class HumanCheck
{
    /** 숨긴 입력칸의 이름입니다. 봇이 채우고 싶어 할 이름을 씁니다. */
    public const TRAP = 'website';
    private const ORIGIN = 'https://challenges.cloudflare.com';

    private readonly string $secret;

    public function __construct(array $environments, private readonly string $verifyUrl = self::ORIGIN . '/turnstile/v0/siteverify')
    {
        $config = $environments['TURNSTILE'] ?? [];
        $site = (string) ($config['SITE_KEY'] ?? '');
        $this->secret = (string) ($config['SECRET_KEY'] ?? '');
        if (($site === '') !== ($this->secret === '')) {
            throw new \RuntimeException('Set both TURNSTILE.SITE_KEY and TURNSTILE.SECRET_KEY, or neither.');
        }
        $this->siteKey = $site === '' ? null : $site;
    }

    /** 화면에 넣을 공개 키입니다. 설정하지 않았으면 null입니다. */
    public readonly ?string $siteKey;

    /**
     * 가입 화면에서만 Turnstile의 스크립트와 프레임을 허용합니다.
     *
     * @return array<string, string>
     */
    public function headers(): array
    {
        return $this->siteKey === null ? [] : [
            'Content-Security-Policy' => "default-src 'self'; script-src 'self' " . self::ORIGIN . '; frame-src ' . self::ORIGIN
                . "; img-src 'self' data:; base-uri 'self'; form-action 'self'; frame-ancestors 'none'; object-src 'none'",
        ];
    }

    /** 문제가 있으면 화면에 보여 줄 메시지를 반환합니다. */
    public function error(string $trap, string $response, string $ip): ?string
    {
        if ($trap !== '') {
            return '자동 입력으로 보여 가입하지 않았습니다. 브라우저의 자동 완성을 끄고 다시 시도하세요.';
        }
        if ($this->siteKey === null) {
            return null;
        }
        if ($response === '' || strlen($response) > 2048) {
            return '자동 가입 방지 확인을 마친 뒤 다시 시도하세요.';
        }
        $result = @file_get_contents($this->verifyUrl, false, stream_context_create(['http' => [
            'method' => 'POST',
            'header' => 'Content-Type: application/x-www-form-urlencoded',
            'content' => http_build_query(['secret' => $this->secret, 'response' => $response, 'remoteip' => $ip]),
            'timeout' => 5,
            'follow_location' => 0,
            'ignore_errors' => true,
        ]]));
        $answer = is_string($result) ? json_decode($result, true) : null;
        if (!is_array($answer) || !isset($answer['success'])) {
            // 확인할 수 없으면 가입을 받지 않습니다. 받으면 이 서비스를 막는 것만으로 봇이 통과합니다.
            error_log('Turnstile did not answer.');
            return '자동 가입 방지 서비스에 연결하지 못했습니다. 잠시 뒤 다시 시도하세요.';
        }
        if ($answer['success'] !== true) {
            error_log('Turnstile rejected a signup: ' . json_encode($answer['error-codes'] ?? []));
            return '자동 가입 방지 확인에 실패했습니다. 다시 시도하세요.';
        }
        return null;
    }
}
