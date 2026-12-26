<?php

namespace Synth\Drivers\Llm\Drivers;

use InvalidArgumentException;
use LengthException;
use Logger;
use Synth\Drivers\Llm\OpenAiCompatibleDriver;
use Synth\Drivers\Llm\Response\CumulativeMessage;
use Synth\Drivers\Llm\Response\JsonReplyStream;
use RuntimeException;

// Stateful provider for connector rows whose driver is "koboldcppjson"; LlmWrapper::legacyConnector() loads it by that name.
// Its open/process/close/fast_request API is what the rest of the server calls.
require_once dirname(__DIR__, 3) . '/drivers/llm/Native/provider_stream.php';

/* kolboldcpp connector */

class KoboldCppJsonDriver
{
    public $primary_handler;
    private ?JsonReplyStream $replyStream = null;
    private bool $sawStop = false;
    private bool $errorEvent = false;

    public $name;

    public $_functionMode;
    public $_extractedbuffer;
    protected $_ignoreRest;
    protected $_functionRawName;
    protected $_functionName;
    protected $_parameterBuff;
    protected $_commandBuffer;
    protected $_jsonMode;
    protected $_jsonBuffer;
    protected ?array $_pendingContextLog = null;

    public function __construct()
    {
        $this->name="koboldcppjson";
        $this->_ignoreRest=false;
        $this->_jsonMode=true; 
        $this->_extractedbuffer="";
        require_once(dirname(__DIR__) . "/Native/jpd.php");
         
    }


    // Background generation uses KoboldCpp's chat API: preserve supplied messages without dialogue JSON/action templates.
    public function fast_request($contextData, $customParms, $callName = '')
    {
        if ($callName === 'formatter') $this->resetReply();
        $stage = in_array($callName, ['standard', 'formatter'], true) ? $callName : null;
        $settings = \Synth\Bootstrap::config('CONNECTOR')[$this->name] ?? [];
        $url = rtrim(strval($settings['url'] ?? ''), '/').'/v1/chat/completions';
        if (!in_array(strtolower(strval(parse_url($url, PHP_URL_SCHEME))), ['http','https'], true)) {
            throw new InvalidArgumentException('KoboldCpp URL must use HTTP or HTTPS.');
        }
        if (!is_array($contextData) || !array_is_list($contextData) || !$contextData) {
            throw new InvalidArgumentException('KoboldCpp messages unavailable.');
        }
        foreach ($contextData as $message) {
            if (!is_array($message) || array_diff(array_keys($message), ['role','content'])
                || !in_array($message['role'] ?? '', ['system','user','assistant'], true)
                || !is_string($message['content'] ?? null) || str_contains($message['content'], "\0")
                || !preg_match('//u', $message['content'])) throw new InvalidArgumentException('Invalid KoboldCpp message.');
        }
        $tokens = intval(\Synth\Bootstrap::config('FORCE_MAX_TOKENS') ?? $customParms['MAX_TOKENS'] ?? $settings['max_tokens'] ?? 512);
        if ($tokens < 1) throw new InvalidArgumentException('Invalid KoboldCpp token limit.');
        $data = [
            'messages'=>$contextData, 'stream'=>false, 'max_tokens'=>$tokens,
            'temperature'=>floatval($settings['temperature'] ?? 0.9),
            'top_p'=>floatval($settings['top_p'] ?? 0.9),
            'min_p'=>floatval($settings['min_p'] ?? 0), 'top_k'=>intval($settings['top_k'] ?? 0),
            'rep_pen'=>floatval($settings['rep_pen'] ?? 1.12),
        ];
        // Sampling extensions remain configurable; request ownership, output format and frozen token limits do not.
        foreach (synthGetEnabledConnectorExtraParameters($settings) as $key=>$value) {
            if (!in_array($key, ['messages','prompt','memory','system','model','stream','max_tokens','max_completion_tokens','max_length',
                'tools','functions','tool_choice','function_call','response_format','grammar'], true)) $data[$key]=$value;
        }
        [$bounds, $maxResponseBytes] = \Synth\Drivers\Llm\LlmWrapper::takeFastOptions($customParms, 1048576);
        if (isset($customParms['response_format']) && is_array($customParms['response_format'])) {
            $data['response_format'] = $customParms['response_format'];
        }
        $body = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (strlen($body)>1048576) throw new LengthException('KoboldCpp request exceeds its bound.');
        $headers = ['Content-Type: application/json'];
        $hasApiKey = is_string($settings['API_KEY'] ?? null) && $settings['API_KEY'] !== '';
        if ($hasApiKey) $headers[] = 'Authorization: Bearer '.$settings['API_KEY'];
        $httpOptions = [
            'follow_location' => !$hasApiKey,
            'synth_kobold_base' => $settings['url'],
            'method'=>'POST', 'header'=>implode("\r\n", $headers), 'content'=>$body,
            'timeout'=>max(1, min(120, intval(\Synth\Bootstrap::config('HTTP_TIMEOUT') ?? 30))),
        ];
        $context = stream_context_create(['http' => $bounds + $httpOptions]);
        $responseHeaders = [];
        $body = synth_provider_fetch($url, $context, $responseHeaders, $maxResponseBytes, dialogue: $stage !== null);
        if ($stage !== null && ($body === false || strlen($body) > $maxResponseBytes)) return '';
        if ($body === false) throw new RuntimeException('KoboldCpp generation failed.');
        if (strlen($body)>$maxResponseBytes) throw new LengthException('KoboldCpp response exceeds its bound.');
        $response = $stage === null ? json_decode($body, true, flags: JSON_THROW_ON_ERROR)
            : \Synth\Drivers\Llm\Response\TwoStepReply::decode($body, $responseHeaders, $stage, 'token', $this->primary_handler);
        if ($stage !== null && ($response === null || strlen($response['choices'][0]['message']['content']) > 65536)) return '';
        $choice = $response['choices'][0] ?? [];
        $text = $choice['message']['content'] ?? null;
        if (!is_string($text) || trim($text)==='' || strlen($text)>65536 || str_contains($text,"\0")
            || !empty($choice['message']['tool_calls']) || !empty($choice['message']['function_call'])) {
            throw new RuntimeException('KoboldCpp returned no usable plain text.');
        }
        return trim($text);
    }

    private function resetReply(): void
    {
        $this->replyStream = null;
        $this->_ignoreRest = false;
        $this->_jsonBuffer = $this->_extractedbuffer = '';
        $this->_commandBuffer = [];
        $this->sawStop = false;
        $this->errorEvent = false;
    }

    public function open(&$inputContextData, $customParms)
    {
        $this->resetReply();
        // Keep the caller's owned history intact; all templates receive the same native tool evidence.
        $contextData = synth_provider_template_context($inputContextData);
        $normalizedContext = [];
        $instruction = '';
        $InstIns = false;
        $path='/api/extra/generate/stream/';
        $settings = \Synth\Bootstrap::config('CONNECTOR')[$this->name] ?? [];
        $url = $settings['url'] . $path;
        $context="";

        
        \Synth\Bootstrap::set('PROMPT_HEAD', strtr(\Synth\Bootstrap::config("PROMPT_HEAD"),["#PLAYER_NAME#"=>\Synth\Bootstrap::config("PLAYER_NAME")]));
        \Synth\Bootstrap::set('SYNTH_PERS', strtr(\Synth\Bootstrap::config("SYNTH_PERS"),["#PLAYER_NAME#"=>\Synth\Bootstrap::config("PLAYER_NAME")]));

        foreach ($contextData as $n=>$s_msg) {	// Have to mangle context format

            if (!isset($s_msg["content"])) {
                Logger::debug("Entry $n without content");
                continue;
            }
            
            if (empty(trim($s_msg["content"]))) {
                unset($contextData[$n]);
                continue;
            } else {
                // This should be customizable per model
                /*
                if ($s_msg["role"]=="user")
                    $normalizedContext[]="### Instruction: ".$s_msg["content"];
                else if ($s_msg["role"]=="assistant")
                    $normalizedContext[]="### Response: ".$s_msg["content"];
                else if ($s_msg["role"]=="system")
                    $normalizedContext[]=$s_msg["content"];
                */
                $normalizedContext[]=$s_msg["content"];
            }
        }

        $stop_sequence=[(\Synth\Bootstrap::config('PLAYER_NAME') . ":"),("\n" . \Synth\Bootstrap::config('PLAYER_NAME') . " "),"Author's notes","###"];

        require_once(dirname(__DIR__, 3) . "/managers/MessageHandler/Native/json_response.php");

        if (function_exists('synthEnsureNarratorJsonResponseState')) {
            synthEnsureNarratorJsonResponseState('KOBOLDCPPJSON');
        }

        // Template files handle COMMAND_PROMPT placement without mutating the static messages[0] prefix.

        if (\Synth\Bootstrap::has('PATCH_PROMPT_ENFORCE_ACTIONS') && \Synth\Bootstrap::config("PATCH_PROMPT_ENFORCE_ACTIONS")) {
            $prefix=((string)\Synth\Bootstrap::config('COMMAND_PROMPT_ENFORCE_ACTIONS'));
        }
        $prefix=((string)\Synth\Bootstrap::config('COMMAND_PROMPT_ENFORCE_ACTIONS'));

        if (strpos(\Synth\Bootstrap::config("SYNTH_PERS"),"#SpeechStyle")!==false) {
            $speechReinforcement="Use #SpeechStyle. ";
        } else
            $speechReinforcement="";

        $contextData[]=[
            'role' => 'user',
            'content' => "{$prefix}. $speechReinforcement Use this JSON object to give your answer: ".json_encode(\Synth\Bootstrap::config("responseTemplate"))
        ];
        
        if (\Synth\Bootstrap::config("CONNECTOR")[$this->name]["template"]=="alpaca") {
           
            include(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . "resources" . DIRECTORY_SEPARATOR . "llm-templates" . DIRECTORY_SEPARATOR .(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["template"] . ".php"));


        } elseif (\Synth\Bootstrap::config("CONNECTOR")[$this->name]["template"]=="vicuna-1") {

            include(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . "resources" . DIRECTORY_SEPARATOR . "llm-templates" . DIRECTORY_SEPARATOR .(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["template"] . ".php"));
           

        }  elseif (\Synth\Bootstrap::config("CONNECTOR")[$this->name]["template"]=="vicuna-1.1") {

            include(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . "resources" . DIRECTORY_SEPARATOR . "llm-templates" . DIRECTORY_SEPARATOR .(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["template"] . ".php"));


        } elseif (\Synth\Bootstrap::config("CONNECTOR")[$this->name]["template"]=="chatml") {

            include(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . "resources" . DIRECTORY_SEPARATOR . "llm-templates" . DIRECTORY_SEPARATOR .(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["template"] . ".php"));


        } elseif (\Synth\Bootstrap::config("CONNECTOR")[$this->name]["template"]=="chatml-c") {

            include(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . "resources" . DIRECTORY_SEPARATOR . "llm-templates" . DIRECTORY_SEPARATOR .(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["template"] . ".php"));


        } elseif (\Synth\Bootstrap::config("CONNECTOR")[$this->name]["template"]=="synthia") {


            include(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . "resources" . DIRECTORY_SEPARATOR . "llm-templates" . DIRECTORY_SEPARATOR .(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["template"] . ".php"));



        } elseif (\Synth\Bootstrap::config("CONNECTOR")[$this->name]["template"]=="extended-alpaca") {

            include(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . "resources" . DIRECTORY_SEPARATOR . "llm-templates" . DIRECTORY_SEPARATOR .(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["template"] . ".php"));


        } elseif (\Synth\Bootstrap::config("CONNECTOR")[$this->name]["template"]=="superHOT") {

            include(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . "resources" . DIRECTORY_SEPARATOR . "llm-templates" . DIRECTORY_SEPARATOR .(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["template"] . ".php"));


        } elseif (\Synth\Bootstrap::config("CONNECTOR")[$this->name]["template"]=="zephyr") {

            include(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . "resources" . DIRECTORY_SEPARATOR . "llm-templates" . DIRECTORY_SEPARATOR .(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["template"] . ".php"));


        } elseif (\Synth\Bootstrap::config("CONNECTOR")[$this->name]["template"]=="openchat") {

           
            include(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . "resources" . DIRECTORY_SEPARATOR . "llm-templates" . DIRECTORY_SEPARATOR .(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["template"] . ".php"));

        } elseif (\Synth\Bootstrap::config("CONNECTOR")[$this->name]["template"]=="dreamgen") {

           
            include(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . "resources" . DIRECTORY_SEPARATOR . "llm-templates" . DIRECTORY_SEPARATOR .(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["template"] . ".php"));

        } elseif (file_exists(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . "resources" . DIRECTORY_SEPARATOR . "llm-templates" . DIRECTORY_SEPARATOR .(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["template"] . ".php"))) {

            Logger::info("Using template ".dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . "resources" . DIRECTORY_SEPARATOR . "llm-templates" . DIRECTORY_SEPARATOR .(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["template"] . ".php"));
            include(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . "resources" . DIRECTORY_SEPARATOR . "llm-templates" . DIRECTORY_SEPARATOR .(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["template"] . ".php"));

        }

       
        
        $TEMPERATURE=((isset(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["temperature"]) ? \Synth\Bootstrap::config("CONNECTOR")[$this->name]["temperature"] : 0.9)+0);
        $REP_PEN=((isset(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["rep_pen"]) ? \Synth\Bootstrap::config("CONNECTOR")[$this->name]["rep_pen"] : 1.12)+0);
        $TOP_P=((isset(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["top_p"]) ? \Synth\Bootstrap::config("CONNECTOR")[$this->name]["top_p"] : 0.9)+0);

        $MAX_TOKENS=((isset(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["max_tokens"]) ? \Synth\Bootstrap::config("CONNECTOR")[$this->name]["max_tokens"] : 48)+0);


        if (\Synth\Bootstrap::config("CONNECTOR")[$this->name]["newline_as_stopseq"]) {
            $stop_sequence[]="\n";
        }

        if (\Synth\Bootstrap::has('more_stopseq')) {
            foreach (\Synth\Bootstrap::config("more_stopseq") as $stopseq)
                $stop_sequence[]=$stopseq;
        }

        
        ///
        $stop_sequence[]=\Synth\Bootstrap::config("CONNECTOR")[$this->name]["eos_token"];
        ///
        $postData = array(

            "prompt"=>$context,
            "temperature"=> $TEMPERATURE,
            "top_p"=>$TOP_P,
            //"max_context_length"=>2048,
            "max_length"=>$MAX_TOKENS,
            "min_p"=>\Synth\Bootstrap::config("CONNECTOR")[$this->name]["min_p"]+0,
            "top_k"=>\Synth\Bootstrap::config("CONNECTOR")[$this->name]["top_k"]+0,
            "rep_pen"=>$REP_PEN,
            "stop_sequence"=>$stop_sequence,
            "use_default_badwordsids"=>\Synth\Bootstrap::config("CONNECTOR")[$this->name]["use_default_badwordsids"],
            "trim_stop"=>true

        );

        if ((isset(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["eos_token"]))&&!empty(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["eos_token"])) {
                $eos_token_allow_grammar='| "'.\Synth\Bootstrap::config("CONNECTOR")[$this->name]["eos_token"].'"';
        } else
            $eos_token_allow_grammar='';

        $postData["grammar"]=\Synth\Bootstrap::config("grammar");

        if (!\Synth\Bootstrap::config("CONNECTOR")[$this->name]["grammar"])
            unset($postData["grammar"]);


        if (isset($customParms["MAX_TOKENS"])) {
            if ($customParms["MAX_TOKENS"]==null) {
                unset($postData["max_length"]);
            } elseif ($customParms["MAX_TOKENS"]) {
                $postData["max_length"]=$customParms["MAX_TOKENS"]+0;
            }
        }

        if (\Synth\Bootstrap::has('FORCE_MAX_TOKENS')) {
            if (\Synth\Bootstrap::config("FORCE_MAX_TOKENS")==null) {
                unset($postData["max_length"]);
            } else {
                $postData["max_length"]=\Synth\Bootstrap::config("FORCE_MAX_TOKENS")+0;
            }

        }

        foreach (synthGetEnabledConnectorExtraParameters(\Synth\Bootstrap::config("CONNECTOR")[$this->name] ?? []) as $k => $v) {
                $postData[$k]=$v;
        }

        \Synth\Bootstrap::setAt('DEBUG_DATA', "koboldcpp_prompt", $postData);

        $headers = ['Content-Type: application/json'];
        $hasApiKey = is_string($settings['API_KEY'] ?? null) && $settings['API_KEY'] !== '';
        if ($hasApiKey) $headers[] = 'Authorization: Bearer '.$settings['API_KEY'];

        $options = array(
            'http' => array(
                'follow_location' => !$hasApiKey,
                'synth_kobold_base' => $settings['url'],
                'method' => 'POST',
                'header' => implode("\r\n", $headers),
                'content' => json_encode($postData)
            )
        );
        error_reporting(E_ALL);
        $context = stream_context_create($options);


        $this->_pendingContextLog = $postData;
        $this->primary_handler = synth_provider_open($url, $context);
        if (!$this->primary_handler) {
            $this->flushContextSentLog();
            Logger::error("Unable to connect to koboldcpp backend!");
            return false;
        }


        $headers = synth_provider_metadata($this->primary_handler)['wrapper_data'] ?? [];
        $statuses = preg_grep('~^HTTP/\S+\s+\d{3}\b~i', $headers);
        if (!preg_match('~^HTTP/\S+\s+2\d\d\b~i', (string) end($statuses))) {
            $this->flushContextSentLog();
            synth_provider_close($this->primary_handler);
            $this->primary_handler = false;
            return false;
        }

        return true;

    }


    public function process()
    {
        if ($this->_ignoreRest || !$this->primary_handler) return -1;
        // Keep a rejected read terminal even for callers that only check isDone().
        $this->_ignoreRest = true;
        $line = synth_provider_line($this->primary_handler);
        file_put_contents(dirname(__DIR__, 3) . "/log/debugStream.log", \Synth\Drivers\Llm\Logging\PrivateReplyAudit::streamChunk((string)$line), FILE_APPEND);

        $this->replyStream ??= new JsonReplyStream();
        if (isset(\Synth\Bootstrap::config('PATCH')["PREAPPEND"])) {
            $this->_jsonBuffer = \Synth\Bootstrap::config("PATCH")["PREAPPEND"];
            \Synth\Bootstrap::unsetPath('PATCH', ["PREAPPEND"]);
        }
        $stream = $this->primary_handler;
        if ($stream instanceof \SynthProviderStream ? $stream->failed() : (stream_get_meta_data($stream)['timed_out'] ?? false)) {
            return -1;
        }
        $done = synth_provider_eof($stream);
        if ($line === false && !$done) return -1;
        $frame = trim((string)$line, " \t\r\n");
        // An error event may carry an access denial on its following data line.
        if (preg_match('/^event:\s*error$/i', $frame)) {
            $this->errorEvent = true;
            if ($done) return -1;
            $this->_ignoreRest = false;
            return '';
        }
        if ($this->errorEvent && ($frame === '' || $done && !str_starts_with($frame, 'data:'))) return -1;
        if ($frame !== '' && !str_starts_with($frame, ':') && !preg_match('/^event:\s*message$/', $frame)) {
            if (!str_starts_with($frame, 'data:')) return -1;
            $payload = json_decode(substr($frame, 5));
            if (OpenAiCompatibleDriver::hasStreamError($payload)) return -1;
            if ($this->sawStop || $this->errorEvent || !is_object($payload)) return -1;
            $data = (array) $payload;
            $token = $data['token'] ?? null;
            $reason = $data['finish_reason'] ?? null;
            if (!is_string($token) || str_contains($token, "\0")
                || ($reason !== null && $reason !== 'stop')) return -1;
            $this->sawStop = $reason === 'stop';
            $this->_jsonBuffer .= $token;
            \Synth\Bootstrap::forget('_JSON_BUFFER');
        } elseif (!$done) {
            $this->_ignoreRest = false;
            return '';
        }
        if ($done && !$this->sawStop) return -1;

        $finalData = $this->replyStream->snapshot((string)$this->_jsonBuffer, $done, $this->_extractedbuffer);
        if ($finalData === false) return -1;
        $this->_ignoreRest = false;
        if (!isset($finalData['message']) || ($finalData['action'] ?? '') === 'Inspect') return '';
        $mangledBuffer = CumulativeMessage::takeDelta($finalData, $this->_extractedbuffer);
        if ($mangledBuffer === null) return '';
        if (isset($finalData["listener"])) {
            if (($finalData["action"] ?? "") === "Talk" && lazyEmpty($finalData["listener"]) && !lazyEmpty($finalData["target"] ?? "")) {
                \Synth\Bootstrap::set('SCRIPTLINE_LISTENER', $finalData["target"]);
            } else {
                \Synth\Bootstrap::set('SCRIPTLINE_LISTENER', $finalData["listener"]);
            }
        }
        if (isset($finalData["mood"])) {
            $finalData["mood"] = extractFirstEmoteMood($finalData["mood"]);
            \Synth\Bootstrap::set('SCRIPTLINE_ANIMATION', GetAnimationHex($finalData["mood"]));
            \Synth\Bootstrap::set('SCRIPTLINE_EXPRESSION', GetExpression($finalData["mood"]));
        }
        \Synth\Bootstrap::set('LAST_LLM_RESPONSE', $finalData);
        return $mangledBuffer;
    }

    // Silent and spoken commands share the same verified final reply.
    public function pendingActionReply(): ?array
    {
        return $this->_ignoreRest ? null : $this->replyStream?->reply;
    }

    public function close()
    {
        // Closing must not drain an unfinished provider response.
        synth_provider_close($this->primary_handler);
        $this->primary_handler = null;
        \Synth\Bootstrap::setAt('DEBUG_DATA', "RAW", $this->_jsonBuffer);

        $this->flushContextSentLog();
        //file_put_contents(dirname(__DIR__, 3) . "/log/output_from_llm.log",$this->_jsonBuffer, FILE_APPEND | LOCK_EX);
        file_put_contents(dirname(__DIR__, 3) . "/log/output_from_llm.log",date(DATE_ATOM)."\n=\n".\Synth\Drivers\Llm\Logging\PrivateReplyAudit::forFile((string)$this->_jsonBuffer)."\n=\n", FILE_APPEND);
        return $this->_jsonBuffer;


    }

    protected function flushContextSentLog(): void
    {
        if ($this->_pendingContextLog === null) {
            return;
        }
        $payload = $this->_pendingContextLog;
        $this->_pendingContextLog = null;
        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($encoded)) {
            $encoded = var_export($payload, true);
        }
        file_put_contents(
            dirname(__DIR__, 3) . "/log/context_sent_to_llm.log",
            date(DATE_ATOM) . "\n=\n" . \Synth\Drivers\Llm\Logging\PrivateReplyAudit::forFile($encoded) . "\n=\n",
            FILE_APPEND
        );
    }

    public function isDone()
    {
        if ($this->_ignoreRest)
            return true;

        return !$this->primary_handler || synth_provider_eof($this->primary_handler);
    }

    public function processActions()
    {
        $parsedResponse = $this->pendingActionReply();
        if ($parsedResponse === null) return [];
        $alreadysent = &\Synth\Managers\DialogueManager\TurnState::current()->alreadySent;
        \Synth\Bootstrap::setAt('DEBUG_DATA', "RAW", $this->_jsonBuffer);
        if (!empty($parsedResponse["action"])) {
            $executionContext = buildFunctionExecutionContextFromResponse($parsedResponse);
            queueFunctionExecutionCommand($this->_commandBuffer, $alreadysent, $executionContext, "koboldcppjson");
        }
        return $this->_commandBuffer;
    }
}
