<?php

namespace App\Services;

use DomainException;
use Illuminate\Support\Facades\Log;
use Throwable;

class UserFacingMessage
{
    public static function fromException(Throwable $exception): string
    {
        $message = trim($exception->getMessage());
        $translations = trans('interface.domain', [], 'ar');

        if (is_array($translations) && isset($translations[$message])) {
            return $translations[$message];
        }

        if ($exception instanceof DomainException && preg_match('/\p{Arabic}/u', $message) === 1
            && preg_match('/SQLSTATE|\b(select|insert|update|delete|constraint|exception|stack trace)\b|[A-Za-z_]+_[A-Za-z_]+/iu', $message) !== 1) {
            return $message;
        }

        $loggedMessage = preg_replace('/(bot\d+:[A-Za-z0-9_-]+|(?:token|secret|password)\s*[:=]\s*\S+|https?:\/\/\S+)/i', '[redacted]', $message);
        Log::warning('A technical or untranslated operation error was hidden from the interface.', [
            'exception' => $exception::class,
            'message' => $loggedMessage,
        ]);

        return trans('interface.errors.operation_failed', [], 'ar');
    }

    public static function auditEvent(string $event): string
    {
        $events = trans('interface.audit_events', [], 'ar');

        if (is_array($events) && isset($events[$event])) {
            return $events[$event];
        }

        $category = explode('.', $event, 2)[0];
        $categories = trans('interface.audit_categories', [], 'ar');

        return is_array($categories) ? ($categories[$category] ?? trans('interface.audit_event', [], 'ar')) : trans('interface.audit_event', [], 'ar');
    }
}
