<?php

namespace Synth\Managers\SpeechManager;

// Turns one uploaded recording into text with the active STT connector (STTFUNCTION). The recording is copied into
// soundcache first, as the connectors read it from there. Moved from the former root stt.php unchanged (coercive
// typing, as it ran there); an unknown connector falls back to stt-none.
final class Transcription
{
    /**
     * @param string $path server root with a trailing separator
     * @param string $root server root without it (where soundcache/ is)
     * @return mixed the connector's answer; the caller trims it
     */
    public static function transcribe(string $path, string $root, string $uploadedFile)
    {
        $STTFUNCTION = \Synth\Bootstrap::config('STTFUNCTION');
        $finalName=$root.DIRECTORY_SEPARATOR."soundcache/_stt_".md5($uploadedFile).".wav";

        @copy($uploadedFile ,$finalName);


        if ($STTFUNCTION=="azure") {

            require_once($path."drivers/stt/Native/stt-azure.php");
            $text= stt($finalName);

        } else if ($STTFUNCTION=="whisper") {

            require_once($path."drivers/stt/Native/stt-whisper.php");
            $text= stt($finalName);

        } else if ($STTFUNCTION=="localwhisper") {
            require_once($path."drivers/stt/Native/stt-localwhisper.php");
            $text= stt($finalName);

        } else if ($STTFUNCTION=="deepgram") {
            require_once($path."drivers/stt/Native/stt-deepgram.php");
            $text= stt($finalName);

        } else if ($STTFUNCTION=="gemini") {
            require_once($path."drivers/stt/Native/stt-gemini.php");
            $text= stt($finalName);

        } else if (file_exists($path . "drivers/stt/Native/stt-{$STTFUNCTION}.php")){
            require_once($path . "drivers/stt/Native/stt-{$STTFUNCTION}.php");
            $text= stt($finalName);
        } else {
            require_once($path."drivers/stt/Native/stt-none.php");
            $text= stt($finalName);
        }

        return $text;
    }
}
