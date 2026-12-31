<?php

namespace Controller\Board;

use Controller\Response;

class PrivacyController extends BoardController
{
    /** GET /privacy */
    public function show(): Response
    {
        $app = $this->environments['APP'] ?? [];
        return $this->page('privacy', '개인정보 처리방침', [
            'operator' => (string) ($app['OPERATOR'] ?? ''),
            'contact' => (string) ($app['CONTACT_EMAIL'] ?? ''),
            'turnstile' => (new HumanCheck($this->environments))->siteKey !== null,
        ]);
    }
}
