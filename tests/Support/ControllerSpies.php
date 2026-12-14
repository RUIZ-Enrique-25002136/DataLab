<?php

declare(strict_types=1);

namespace Tests\Support {
    /**
     * Espion pour capturer les appels à mail() depuis App\Controller\* sans invoquer sendmail.
     */
    final class MailSpy
    {
        /** @var array<int, array{to: string, subject: string, message: string, headers: array<string, string>|string, params: string}> */
        public static array $sent = [];

        public static bool $returnValue = true;

        public static function reset(): void
        {
            self::$sent = [];
            self::$returnValue = true;
        }

        /**
         * @return array{to: string, subject: string, message: string, headers: array<string, string>|string, params: string}|null
         */
        public static function last(): ?array
        {
            if (self::$sent === []) {
                return null;
            }

            return self::$sent[count(self::$sent) - 1];
        }
    }

    /**
     * Espion pour capturer session_regenerate_id() et session_destroy() depuis App\Controller\*.
     */
    final class SessionSpy
    {
        /** @var array<int, bool> Valeurs de $delete_old_session passées à session_regenerate_id() */
        public static array $regenerated = [];

        public static int $destroyed = 0;

        public static bool $delegateToNative = false;

        public static function reset(): void
        {
            self::$regenerated = [];
            self::$destroyed = 0;
            self::$delegateToNative = false;
        }
    }
}

namespace App\Controller {
    use Tests\Support\MailSpy;
    use Tests\Support\SessionSpy;

    /**
     * @param array<string, string>|string $additional_headers
     */
    function mail(
        string $to,
        string $subject,
        string $message,
        array|string $additional_headers = [],
        string $additional_params = ''
    ): bool {
        MailSpy::$sent[] = [
            'to'      => $to,
            'subject' => $subject,
            'message' => $message,
            'headers' => $additional_headers,
            'params'  => $additional_params,
        ];

        return MailSpy::$returnValue;
    }

    function session_regenerate_id(bool $delete_old_session = false): bool
    {
        SessionSpy::$regenerated[] = $delete_old_session;

        if (SessionSpy::$delegateToNative) {
            return \session_regenerate_id($delete_old_session);
        }

        return true;
    }

    function session_destroy(): bool
    {
        SessionSpy::$destroyed++;

        if (SessionSpy::$delegateToNative) {
            return \session_destroy();
        }

        return true;
    }
}
