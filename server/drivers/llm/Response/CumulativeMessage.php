<?php

declare(strict_types=1);

namespace Synth\Drivers\Llm\Response;

final class CumulativeMessage
{
    // A partial decode can shrink or revise the message. Wait for the same prefix
    // to reappear without publishing that snapshot's text or routing metadata.
    public static function takeDelta(array &$reply, string &$prefix): ?string
    {
        $message = $reply['message'];
        if (is_array($message)) {
            if (!array_is_list($message)) {
                return null;
            }
            foreach ($message as $part) {
                if (!is_string($part)) {
                    return null;
                }
            }
            $message = implode(',', $message);
        }
        if (!is_string($message) || !str_starts_with($message, $prefix)) {
            return null;
        }

        $delta = substr($message, strlen($prefix));
        $prefix = $reply['message'] = $message;
        return $delta;
    }
}
