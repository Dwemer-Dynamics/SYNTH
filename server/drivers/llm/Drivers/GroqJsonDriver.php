<?php

namespace Synth\Drivers\Llm\Drivers;

use Logger;
use Synth\Drivers\Llm\Response\CumulativeMessage;
use Synth\Drivers\Llm\Response\JsonReplyStream;

// Stateful provider for connector rows whose driver is "groqjson"; LlmWrapper::legacyConnector() loads it by that name.
// Its open/process/close/fast_request API is what the rest of the server calls.
require_once __DIR__ . '/../../../lib/autoload.php';
require_once dirname(__DIR__, 3) . '/drivers/llm/Native/provider_stream.php';

$enginePath = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR;
require_once($enginePath . "managers/ServerStatus/Native/tokenizer_helper_functions.php");

class GroqJsonDriver
{
    public $primary_handler;
    private ?JsonReplyStream $replyStream = null;

    public $name;

    protected $_functionName;
    protected $_parameterBuff;
    protected $_commandBuffer;
    protected $_numOutputTokens;
    protected $_dataSent;
    protected $_fid;
    protected $_buffer;
    protected $_stopProc;
    protected $_is_streaming;
    protected $_is_reasoning;
    protected $_is_openai_model;
    protected $_model;
    protected $_url;
    protected $_remove_cot;
    protected $_disable_reasoning;
    protected $_cot_tag_base;
    protected $_output_buffer;
    protected $_timeout;
    public $_extractedbuffer;
    protected $_lastStreamedObject;
    protected ?array $_pendingContextLog = null;

    public function __construct()
    {
        $this->name="groqjson";
        $this->_commandBuffer=[];
        $this->_stopProc=false;
        $this->_extractedbuffer="";
        $this->_is_streaming=false; // Groq doesn't support streaming with JSON mode
        $this->_is_reasoning=false;
        $this->_is_openai_model=false;
        $this->_model="";
        $this->_url="";
        $this->_remove_cot=false; // Groq handles reasoning internally with reasoning_format=hidden
        $this->_disable_reasoning=false;
        $this->_cot_tag_base="think";
        $this->_output_buffer="";
        $this->_timeout=30;
        require_once(dirname(__DIR__) . "/Native/jpd.php");
    }

    protected function isReasoningModel($s_model) {
        $b_res = false;
        if (strlen($s_model) > 0) {
            // Groq reasoning models
            $i_pos = stripos($s_model, "deepseek-r");
            if ($i_pos === false)
                $i_pos = stripos($s_model, "qwq-32b");
            if ($i_pos === false)
                $i_pos = stripos($s_model, "qwq-max");
            if ($i_pos === false)
                $i_pos = stripos($s_model, "gpt-oss-120b");
            if ($i_pos === false)
                $i_pos = stripos($s_model, "gpt-oss-20b");
            if ($i_pos === false)
                $i_pos = stripos($s_model, "-thinking");
            if ($i_pos === false)
                $i_pos = stripos($s_model, ":thinking");
            if ($i_pos === false)
                $i_pos = stripos($s_model, "-reasoning");

            $b_res = (!($i_pos === false));
        }
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'GROQ', "is reasoning $s_model / $i_pos ". ($b_res ? "Y" : "N") );
        return $b_res;
    }

    protected function isOpenAIModel($s_model="") {
        // Check if this is an OpenAI o-series reasoning model on Groq
        $b_res = false;
        if (strlen($s_model) > 0) {
            $i_pos = stripos($s_model, "gpt-oss-120b");
            if ($i_pos === false)
                $i_pos = stripos($s_model, "gpt-oss-20b");

            $b_res = (!($i_pos === false));
        }
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'GROQ', "is openai model $s_model / $i_pos ". ($b_res ? "Y" : "N") );
        return $b_res;
    }

    protected function init_connector($customParms) {
        $this->_url = (isset(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["url"])) ? \Synth\Bootstrap::config("CONNECTOR")[$this->name]["url"] : "";
        if (strlen($this->_url) < 6)
            Logger::error("{$this->name} connector - missing url!");

        $this->_remove_cot = (\Synth\Bootstrap::config("CONNECTOR")[$this->name]["remove_chain_of_thought"] ?? false);
        $this->_disable_reasoning = (\Synth\Bootstrap::config("CONNECTOR")[$this->name]["disable_model_reasoning"] ?? false);

        $default_model = 'llama-3.3-70b-versatile';

        $this->_model = \Synth\Bootstrap::config("CONNECTOR")[$this->name]["model"] ?? $default_model;
        // Allow model override from custom parameters
        $this->_model = isset($customParms["model"]) ? $customParms["model"] : $this->_model;

        $this->_is_openai_model = $this->isOpenAIModel($this->_model);

        $this->_is_reasoning = \Synth\Bootstrap::config("CONNECTOR")[$this->name]["reasoning_model"] ?? false;
        if (!$this->_is_reasoning)
            $this->_is_reasoning = $this->isReasoningModel($this->_model);
        $this->_timeout = ($this->_is_reasoning) ? 90 : 30;
    }

    private function resetReply(): void
    {
        $this->replyStream = null;
        $this->_stopProc = false;
        $this->_buffer = $this->_extractedbuffer = '';
        $this->_commandBuffer = [];
        $this->_lastStreamedObject = null;
    }

    public function open($contextData, $customParms)
    {
        $this->resetReply();
        $this->init_connector($customParms);

        $MAX_TOKENS=intval((isset(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["max_tokens"]) ? \Synth\Bootstrap::config("CONNECTOR")[$this->name]["max_tokens"] : 48));

        // Memory embedding handling
        if (isset(\Synth\Bootstrap::config('FEATURES')["MEMORY_EMBEDDING"]["ENABLED"]) && \Synth\Bootstrap::config("FEATURES")["MEMORY_EMBEDDING"]["ENABLED"] && \Synth\Bootstrap::has('MEMORY_STATEMENT') ) {
            foreach ($contextData as $n=>$contextline)  {
                if (is_array($contextline)) {
                    if (strpos($contextline["content"],"#MEMORY")===0) {
                        $contextData[$n]["content"]=str_replace("#MEMORY","##\nMEMORY\n",$contextline["content"]."\n##\n");
                    } else if (strpos($contextline["content"],\Synth\Bootstrap::config("MEMORY_STATEMENT"))!==false) {
                        $contextData[$n]["content"]=str_replace(\Synth\Bootstrap::config("MEMORY_STATEMENT"),"(USE MEMORY reference)",$contextline["content"]);
                    }
                }
            }
        }

        require_once(dirname(__DIR__, 3) . "/managers/MessageHandler/Native/json_response.php");

        if (function_exists('synthEnsureNarratorJsonResponseState')) {
            synthEnsureNarratorJsonResponseState('GROQJSON');
        }

        if (\Synth\Bootstrap::has('PATCH_PROMPT_ENFORCE_ACTIONS') && \Synth\Bootstrap::config("PATCH_PROMPT_ENFORCE_ACTIONS")) {
            $prefix=((string)\Synth\Bootstrap::config('COMMAND_PROMPT_ENFORCE_ACTIONS'));
        } else {
            $prefix="";
        }

        $b_speech_style = (
            (\Synth\Bootstrap::has('SYNTH_SPEECHSTYLE') && (!empty(\Synth\Bootstrap::config('SYNTH_SPEECHSTYLE')))) ||
            (stripos(\Synth\Bootstrap::config("SYNTH_PERS"),"#SpeechStyle")!==false)
        );
        if ($b_speech_style) {
            $speechReinforcement="Check reference #SpeechStyle.";
        } else
            $speechReinforcement="";

        $contextData[]=[
            'role' => 'user',
            'content' => "{$prefix}. $speechReinforcement \nUse only this JSON object to give your answer and do not send any other characters outside of this JSON structure: \n".json_encode(\Synth\Bootstrap::config("responseTemplate"),JSON_PRETTY_PRINT)
        ];

        if (\Synth\Bootstrap::has('FUNCTIONS_ARE_ENABLED') && \Synth\Bootstrap::config("FUNCTIONS_ARE_ENABLED")) {
            $commandPrompt = (string) (\Synth\Bootstrap::config("COMMAND_PROMPT") ?? '');
            $trimmedCommand = trim($commandPrompt);
            if ($trimmedCommand !== '') {
                $targetIdx = 0;
                $alreadyRendered = false;
                foreach ($contextData as $idx => $entry) {
                    if (is_array($entry) && ($entry["role"] ?? "") === "system") {
                        $targetIdx = $idx;
                        $systemContent = strval($entry["content"] ?? '');
                        if (str_contains($systemContent, $trimmedCommand)
                            || str_contains($systemContent, '<general_instructions>')
                            || str_contains($systemContent, '## General Instructions')) {
                            $alreadyRendered = true;
                        }
                    }
                }
                if (!$alreadyRendered && isset($contextData[$targetIdx]) && is_array($contextData[$targetIdx])) {
                    $contextData[$targetIdx]["content"] = strval($contextData[$targetIdx]["content"] ?? '') . $commandPrompt;
                }
            }
        }

        $pb=[];
        $pb["user"]="";
        $pb["system"]="";

        $contextDataOrig=array_values(synth_provider_dialogue_context($contextData));
        $n_last_context = count($contextDataOrig) - 1;
        $lastrole="";
        $assistantRoleBuffer="";

        foreach ($contextDataOrig as $n=>$element) {

            if (!is_array($element)) {
                Logger::debug("Warning: $n=>$element was not an array");
                continue;
            }

            if (($n >= $n_last_context) && ($element["role"] != "tool")) {
                $pb["user"].=$element["content"];
                $contextDataCopy[]=$element;

            } else {

                if ($lastrole=="assistant" && $lastrole!=$element["role"] && $element["role"]!="tool" && !empty($assistantRoleBuffer)) {
                    $contextDataCopy[]=[
                        "role"=>"assistant",
                        "content"=>synth_provider_dialogue_history(strval(\Synth\Bootstrap::config("SYNTH_NAME")), strval($lastTargetBuffer), $assistantRoleBuffer)
                    ];
                    $lastTargetBuffer="";
                    $assistantRoleBuffer="";
                    $lastrole=$element["role"];
                }

                if ($element["role"]=="system") {
                    if ($pb["system"] === "") {
                        $pb["system"]=$element["content"]."\nThis is the script history for this story\n#CONTEXT_HISTORY\n";
                        $contextDataCopy[]=$element;
                    } else {
                        // Groq/strict Jinja templates expect a single leading system message; wrap post-history live context as user data.
                        $pb["system"].="\n".$element["content"]."\n";
                        $contextDataCopy[]=["role"=>"user","content"=>"[Live Scene Context]\n".$element["content"]];
                    }

                } else if ($element["role"]=="user") {
                    if (empty($element["content"])) {
                        Logger::debug("Empty element[content]".__FILE__." ".__LINE__);
                    } else
                        $contextDataCopy[]=$element;

                    $pb["system"].=trim($element["content"])."\n";

                } else if ($element["role"]=="assistant") {
                    $assistantAppearedInhistory=true;
                    $dialogueTarget=extractDialogueTarget($element["content"]) ?? [];
                    if (isset($element["tool_calls"])) {
                        $pb["system"].=(\Synth\Bootstrap::config('SYNTH_NAME') . " issued ACTION {$element["tool_calls"][0]["function"]["name"]}");
                        $lastAction=(\Synth\Bootstrap::config('SYNTH_NAME') . " issued ACTION {$element["tool_calls"][0]["function"]["name"]} {$element["tool_calls"][0]["function"]["arguments"]}, #RESULT#");
                        $lastActionName=$element["tool_calls"][0]["function"]["name"];
                        $localFuncCodeName=getFunctionCodeName($element["tool_calls"][0]["function"]["name"]);
                        $localArguments=json_decode($element["tool_calls"][0]["function"]["arguments"],true);
                        if (!is_array($localArguments)) {
                            $localArguments = [];
                        }
                        $actionTargetValue = synthExtractActionArgumentTargetValue($localArguments);
                        $actionDialogueTarget = extractDialogueTarget($element["content"] ?? '') ?? [];
                        if (isset(\Synth\Bootstrap::config('F_RETURNMESSAGES')[$localFuncCodeName])) {
                            $lastAction=synthFormatReturnMessageTemplate($localFuncCodeName, $localArguments);
                        }
                        $contextDataCopy[]=[
                                "role"=>"assistant",
                                "content"=>synth_provider_action_history(strval(\Synth\Bootstrap::config("SYNTH_NAME")), strval($actionDialogueTarget["target"] ?? ""), strval($lastActionName), strval($actionTargetValue))
                            ];

                        $gameRequestCopy=\Synth\Bootstrap::gameRequest();
                        $gameRequestCopy[3]=synth_provider_action_history(strval(\Synth\Bootstrap::config("SYNTH_NAME")), strval($actionDialogueTarget["target"] ?? ""), strval($lastActionName), strval($actionTargetValue));
                        $gameRequestCopy[0]="logaction";
                        logEvent($gameRequestCopy);

                        unset($contextData[$n]);
                    } else {
                        if (!empty($element["_synth_compact_history"])) {
                            $content = trim((string)$element["content"]);
                            $contextDataCopy[] = ["role" => "assistant", "content" => $content];
                            $pb["system"] .= $content . "\n";
                            $lastrole = "assistant";
                            continue;
                        }

                        $alreadyJs=json_decode($element["content"],true);
                        if (is_array($alreadyJs)) {
                            $contextDataCopy[]=[
                                    "role"=>"assistant",
                                    "content"=>json_encode($alreadyJs)
                                ];
                        } else {
                            $pb["system"].=$element["content"]."\n";
                            $assistantRoleBuffer.=$dialogueTarget["cleanedString"];
                            $lastTargetBuffer=$dialogueTarget["target"];
                            unset($contextData[$n]);
                        }
                    }

                } else if ($element["role"]=="tool") {

                        if (!empty($element["content"]) || isset($element['_synth_action_status'])) {
                            $pb["system"].=$element["content"]."\n";

                            \Synth\Bootstrap::set('PATCH_STORE_FUNC_RES_ACTION', $localFuncCodeName);
                             if (!isset($element['_synth_action_status']) && stripos($element["content"],"error")===0) {
                                \Synth\Bootstrap::set('PATCH_STORE_FUNC_RES', (\Synth\Bootstrap::config('SYNTH_NAME') . " issued ACTION, but {$element["content"]}"));
                                $contextDataCopy[]=[
                                    "role"=>"user",
                                    "content"=>synthBuildNarratorContextLine(("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " used action $lastActionName). " . \Synth\Bootstrap::config('PATCH_STORE_FUNC_RES')))

                                ];
                            } else {

                                \Synth\Bootstrap::set('PATCH_STORE_FUNC_RES', synth_provider_tool_result($lastAction, strval($element["content"]), $element['_synth_action_status'] ?? null));
                                $contextDataCopy[]=[
                                    "role"=>"user",
                                    "content"=>synthBuildNarratorContextLine(("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " used action $lastActionName). " . \Synth\Bootstrap::config('PATCH_STORE_FUNC_RES'))),

                                ];
                            }
                        } else {
                            ;
                        }

                }

            }

            $lastrole=$element["role"];
        }

        $contextData=$contextDataCopy;

        // Compact and remove context elements with empty content
        $contextDataCopy=[];
        foreach ($contextData as $n=>$element) {
            if (!empty($element["content"])) {
                $contextDataCopy[]=$element;
            }
        }

        if ((isset(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["PREFILL_JSON"])) && (\Synth\Bootstrap::config("CONNECTOR")[$this->name]["PREFILL_JSON"])) {
            \Synth\Bootstrap::setAt('PATCH', "PREAPPEND", synth_provider_json_prefill(strval(\Synth\Bootstrap::config("SYNTH_NAME"))));
            $contextDataCopy[]=["role"=>"assistant","content"=>\Synth\Bootstrap::config("PATCH")["PREAPPEND"]];
        }

        $contextData=$contextDataCopy;

        $temperature = floatval((\Synth\Bootstrap::config("CONNECTOR")[$this->name]["temperature"]) ? : 1.0);
        // Groq requirement: temperature must be > 1e-8
        if ($temperature < 0.000001) $temperature = 0.000001;
        else if ($temperature > 2.0) $temperature = 2.0;

        $presence_penalty = floatval((\Synth\Bootstrap::config("CONNECTOR")[$this->name]["presence_penalty"]) ? : 0.0);
        if ($presence_penalty < -2.0) $presence_penalty = -2.0;
        else if ($presence_penalty > 2.0) $presence_penalty = 2.0;

        $frequency_penalty = floatval((\Synth\Bootstrap::config("CONNECTOR")[$this->name]["frequency_penalty"]) ? : 0.0);
        if ($frequency_penalty < -2.0) $frequency_penalty = -2.0;
        else if ($frequency_penalty > 2.0) $frequency_penalty = 2.0;

        $top_p = floatval((\Synth\Bootstrap::config("CONNECTOR")[$this->name]["top_p"]) ? : 1.0);
        if ($top_p > 1) $top_p = 1.0;
        else if ($top_p < 0.0) $top_p = 0.0;

        if (isset($customParms["MAX_TOKENS"])) {
            $MAX_TOKENS=intval($customParms["MAX_TOKENS"]);
            unset($customParms["MAX_TOKENS"]);
        }
        if (\Synth\Bootstrap::has('FORCE_MAX_TOKENS')) {
            $MAX_TOKENS=intval(\Synth\Bootstrap::config("FORCE_MAX_TOKENS"));
        }

        // Build request data - Groq uses OpenAI format
        $data = array(
            'model' => $this->_model,
            'messages' => $contextData,
            'stream' => $this->_is_streaming,
            'max_completion_tokens' => $MAX_TOKENS,
            'temperature' => $temperature,
            'top_p' => $top_p,
            'presence_penalty' => $presence_penalty,
            'frequency_penalty' => $frequency_penalty,
            'response_format'=>["type"=>"json_object"]
        );

        // Handle reasoning models
        if ($this->_is_reasoning) {
            /* Groq reasoning model parameters:
               - reasoning_format: parsed/raw/hidden
               - reasoning_effort: low/medium/high (GPT-OSS models only)
            */
            if ($this->_is_openai_model) {
                $data['include_reasoning'] = false;
                if ($this->_disable_reasoning)
                    $data['reasoning_effort'] = "low";
            } else {
                $data['reasoning_format'] = "hidden";
            }
        }

        // Groq doesn't support json_schema response format on most models
        // Keep using json_object for compatibility
        if (isset(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["json_schema"]) && \Synth\Bootstrap::config("CONNECTOR")[$this->name]["json_schema"]) {
            // Note: json_schema is not widely supported on Groq, so we stick with json_object
            // Only specific models support structured outputs: https://console.groq.com/docs/structured-outputs#supported-models
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'GROQ', "json_schema setting is enabled but not supported on most Groq models - using json_object instead");
        }

        if ($MAX_TOKENS<1) {
            unset($data["max_completion_tokens"]);
            unset($data["max_tokens"]);
        }

        foreach (synthGetEnabledConnectorExtraParameters(\Synth\Bootstrap::config("CONNECTOR")[$this->name] ?? []) as $k => $v) {
                $data[$k]=$v;
        }

        \Synth\Bootstrap::setAt('DEBUG_DATA', "full", ($data));

        $this->_pendingContextLog = $data;

        $apiKey = strval(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["API_KEY"] ?? '');
        $headers = array(
            'Content-Type: application/json',
            'Authorization: Bearer ' . $apiKey
        );

        $timeout = max(intval((\Synth\Bootstrap::config("HTTP_TIMEOUT")) ?? 30), $this->_timeout);
        $options = array(
            'http' => array(
                'method' => 'POST',
                'follow_location' => ($apiKey === ''),
                'header' => implode("\r\n", $headers),
                'content' => json_encode($data),
                'timeout' => $timeout,
                "ignore_errors" => true
            )
        );

        $context = stream_context_create($options);

        $this->primary_handler = synth_provider_open($this->_url, $context);
        if (!$this->primary_handler) {
            $this->flushContextSentLog();
            $error=error_get_last();
            Logger::error(trim(print_r($error,true)));

            if (\Synth\Bootstrap::db()) {
                (new \Synth\Core\DbManager\Dao\ProviderAuditDao(\Synth\Bootstrap::db()))->record(
                    array(
                        'request' => json_encode($data),
                        'result' => $error["message"],
                        'connector'=>$this->name,
                        'url'=>$this->_url
                    ));
            }
            return null;
        } else {
            // Use the final HTTP response after interim headers and any keyless redirects.
            $headers = synth_provider_metadata($this->primary_handler)['wrapper_data'] ?? [];
            $statuses = preg_grep('~^HTTP/\S+\s+\d{3}\b~i', $headers);
            $status_line = (string) end($statuses);
            if (!preg_match('~^HTTP/\S+\s+2\d\d\b~i', $status_line)) {
                $response = synth_provider_contents($this->primary_handler);
                $error_message = "Request to groqjson connector failed: {$this->_url} {$status_line}.\n Response body: {$response}.\n model: {$this->_model}";
                trigger_error($error_message, E_USER_WARNING);

                if (\Synth\Bootstrap::db()) {
                    (new \Synth\Core\DbManager\Dao\ProviderAuditDao(\Synth\Bootstrap::db()))->record(
                        array(
                            'request' => json_encode($data),
                            'result' => $error_message,
                            'connector'=>$this->name,
                            'url'=>$this->_url
                        ));
                }

                $this->close();
                $this->primary_handler=false;
                return null;
            }
        }

        $this->_dataSent=json_encode($data);

        file_put_contents(dirname(__DIR__, 3) . "/log/output_from_llm.log","\n== ".date(DATE_ATOM)." START\n\n", FILE_APPEND);
        return true;

    }

    public function process()
    {
        if ($this->_stopProc || !$this->primary_handler) return -1;
        // Keep a rejected read terminal even for callers that only check isDone().
        $this->_stopProc = true;
        $line = synth_provider_contents($this->primary_handler);
        file_put_contents(dirname(__DIR__, 3) . "/log/debugStream.log", \Synth\Drivers\Llm\Logging\PrivateReplyAudit::streamChunk((string)$line), FILE_APPEND);

        $this->replyStream ??= new JsonReplyStream();
        if (isset(\Synth\Bootstrap::config('PATCH')["PREAPPEND"])) {
            $this->_buffer = \Synth\Bootstrap::config("PATCH")["PREAPPEND"];
            \Synth\Bootstrap::unsetPath('PATCH', ["PREAPPEND"]);
        }
        $data = $this->replyStream->event($this->primary_handler, $line, false);
        if ($data === false || isset($data['usage']['error'])) return -1;
        $done = synth_provider_eof($this->primary_handler);
        $choice = $data['choices'][0] ?? [];
        // Groq JSON mode returns one message, which may span multiple lines.
        $part = $choice['message'] ?? [];
        $content = $part['content'] ?? null;
        if (!$done || ($choice['finish_reason'] ?? null) !== 'stop' || isset($choice['delta'])
            || !empty($part['refusal']) || !empty($part['tool_calls']) || !empty($part['function_call'])
            || !is_string($content) || str_contains($content, "\0")) return -1;
        if (isset($data['usage'])) $this->_lastStreamedObject = $data;
        $this->_buffer .= trim($content);
        $this->_numOutputTokens++;

        $finalData = $this->replyStream->snapshot((string)$this->_buffer, $done, $this->_extractedbuffer);
        if ($finalData === false) return -1;
        $this->_stopProc = false;
        if (!isset($finalData['message'])) return '';
        $mangledBuffer = CumulativeMessage::takeDelta($finalData, $this->_extractedbuffer);
        if ($mangledBuffer === null) return '';
        if (isset($finalData["listener"])) {
            \Synth\Bootstrap::set('SCRIPTLINE_LISTENER', $finalData["listener"]);
        }
        if (isset($finalData["target"]) && !empty($finalData["target"]) && ($finalData["action"] ?? "")=="Talk") {
            \Synth\Bootstrap::set('SCRIPTLINE_LISTENER', $finalData["target"]);
        }

        if (isset($finalData["lang"])) {
            \Synth\Bootstrap::set('LLM_LANG', preg_replace('/[^a-z\-]/i', '', strtolower(trim($finalData["lang"]))));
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
        return $this->_stopProc ? null : $this->replyStream?->reply;
    }

    public function close($callName='')
    {
        if ($this->primary_handler) {
            synth_provider_close($this->primary_handler);
        }

        if (empty($callName))
            $callName=$this->name;
        else
            $callName=$this->name."/".$callName;

        $json_response=$this->_lastStreamedObject;

        if ($json_response) {
                if (\Synth\Bootstrap::db()) {
                    (new \Synth\Core\DbManager\Dao\ProviderAuditDao(\Synth\Bootstrap::db()))->record(
                        array(
                            'request' => json_encode($this->_dataSent),
                            'result' => "Ok",
                            'usage'=>json_encode($json_response["usage"]),
                            'connector'=>$callName,
                            'url'=>$this->_url
                        ));
                }

        }
        else {
                if (\Synth\Bootstrap::db()) {
                    (new \Synth\Core\DbManager\Dao\ProviderAuditDao(\Synth\Bootstrap::db()))->record(
                        array(
                            'request' => json_encode($this->_dataSent),
                            'result' => (!empty($this->_buffer))?"Ok":"ERROR|INVALID JSON RESPONSE",
                            'connector'=>$this->name,
                            'url'=>$this->_url
                        ));
                }
        }

        $this->flushContextSentLog();
        file_put_contents(dirname(__DIR__, 3) . "/log/output_from_llm.log", \Synth\Drivers\Llm\Logging\PrivateReplyAudit::forFile((string)$this->_buffer) . "\n"."\n== ".date(DATE_ATOM)." END\n\n", FILE_APPEND);

        return $this->_buffer;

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

    public function processActions()
    {
        $parsedResponse = $this->pendingActionReply();
        if ($parsedResponse === null) return [];
        $alreadysent = &\Synth\Managers\DialogueManager\TurnState::current()->alreadySent;
        \Synth\Bootstrap::setAt('DEBUG_DATA', "RAW", $this->_buffer);
        if (!empty($parsedResponse["action"])) {
            $parsedResponse["target"] ??= "";
            $executionContext = buildFunctionExecutionContextFromResponse($parsedResponse);
            queueFunctionExecutionCommand($this->_commandBuffer, $alreadysent, $executionContext, "groqjson");
        }
        if (ob_get_level()) @ob_flush();
        return $this->_commandBuffer;
    }

    public function isDone()
    {
        return $this->_stopProc || !$this->primary_handler || synth_provider_eof($this->primary_handler);
    }

    public function fast_request($contextData, $customParms,$callName='')
    {
        if ($callName === 'formatter') $this->resetReply();
        $stage = in_array($callName, ['standard', 'formatter'], true) ? $callName : null;
        $this->init_connector($customParms);

        require_once(dirname(__DIR__, 3) . "/managers/MessageHandler/Native/json_response.php");
        if (function_exists('synthEnsureNarratorJsonResponseState')) {
            synthEnsureNarratorJsonResponseState('GROQJSON_FAST');
        }

        if (empty($callName))
            $callName=$this->name;
        else
            $callName=$this->name."/".$callName;

        $MAX_TOKENS=intval((isset(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["max_tokens"]) ? \Synth\Bootstrap::config("CONNECTOR")[$this->name]["max_tokens"] : 512));

        $temperature = floatval((\Synth\Bootstrap::config("CONNECTOR")[$this->name]["temperature"]) ? : 0.7);
        // Groq requirement: temperature must be > 1e-8
        if ($temperature < 0.000001) $temperature = 0.000001;
        else if ($temperature > 2.0) $temperature = 2.0;

        $presence_penalty = floatval((\Synth\Bootstrap::config("CONNECTOR")[$this->name]["presence_penalty"]) ? : 0.0);
        if ($presence_penalty < -2.0) $presence_penalty = -2.0;
        else if ($presence_penalty > 2.0) $presence_penalty = 2.0;

        $frequency_penalty = floatval((\Synth\Bootstrap::config("CONNECTOR")[$this->name]["frequency_penalty"]) ? : 0.0);
        if ($frequency_penalty < -2.0) $frequency_penalty = -2.0;
        else if ($frequency_penalty > 2.0) $frequency_penalty = 2.0;

        $top_p = floatval((\Synth\Bootstrap::config("CONNECTOR")[$this->name]["top_p"]) ? : 1.0);
        if ($top_p > 1) $top_p = 1.0;
        else if ($top_p < 0.0) $top_p = 0.0;

        if (isset($customParms["MAX_TOKENS"])) {
            $MAX_TOKENS=intval($customParms["MAX_TOKENS"]);
            unset($customParms["MAX_TOKENS"]);
        }
        if (\Synth\Bootstrap::has('FORCE_MAX_TOKENS')) {
            $MAX_TOKENS=intval(\Synth\Bootstrap::config("FORCE_MAX_TOKENS"));
        }

        $data = array(
            'model' => $this->_model,
            'messages' => $contextData,
            'stream' => false,
            'max_completion_tokens' => $MAX_TOKENS,
            'temperature' => $temperature,
            'top_p' => $top_p,
            'presence_penalty' => $presence_penalty,
            'frequency_penalty' => $frequency_penalty
        );

        if ($this->_is_reasoning) {
            if ($this->_is_openai_model) {
                $data['include_reasoning'] = false;
                if ($this->_disable_reasoning)
                    $data['reasoning_effort'] = "low";
            } else {
                $data['reasoning_format'] = "hidden";
            }
        }

        if (isset(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["stop"])&&sizeof(\Synth\Bootstrap::config("CONNECTOR")[$this->name]["stop"])>0) {
            $data["stop"]=\Synth\Bootstrap::config("CONNECTOR")[$this->name]["stop"];
        }

        if ($MAX_TOKENS<1) {
            unset($data["max_completion_tokens"]);
            unset($data["max_tokens"]);
        }

        foreach (synthGetEnabledConnectorExtraParameters(\Synth\Bootstrap::config("CONNECTOR")[$this->name] ?? []) as $k => $v) {
                $data[$k]=$v;
        }

        \Synth\Bootstrap::setAt('DEBUG_DATA', "full", ($data));

        $apiKey = strval(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["API_KEY"] ?? '');
        $headers = array(
            'Content-Type: application/json',
            'Authorization: Bearer ' . $apiKey,
            "HTTP-Referer:  https://dwemerdynamics.com/",
            "X-Title: Dwemer Dynamics"
        );

        $timeout = max(intval((\Synth\Bootstrap::config("HTTP_TIMEOUT")) ?? 30), $this->_timeout);
        $options = array(
            'http' => array(
                'method' => 'POST',
                'follow_location' => ($apiKey === ''),
                'header' => implode("\r\n", $headers),
                'content' => json_encode($data),
                'timeout' => $timeout
            )
        );

        $context = stream_context_create($options);

        file_put_contents(dirname(__DIR__, 3) . "/log/context_sent_to_llm_fast.log",date(DATE_ATOM)."\n=\n".\Synth\Drivers\Llm\Logging\PrivateReplyAudit::forFile(var_export($data,true))."\n=\n", FILE_APPEND);

        $json_response=synth_provider_fetch($this->_url, $context, $responseHeaders, dialogue: $stage !== null);
        file_put_contents(dirname(__DIR__, 3) . "/log/output_from_llm_fast.log",date(DATE_ATOM)."\n=\n".\Synth\Drivers\Llm\Logging\PrivateReplyAudit::forFile((string)$json_response)."\n=\n", FILE_APPEND);

        if ($json_response) {
            $text_response = $stage === null ? json_decode($json_response, true)
                : \Synth\Drivers\Llm\Response\TwoStepReply::decode(
                    $json_response, $responseHeaders ?? [], $stage, 'message', $this->primary_handler
                );
            if ($stage !== null && $text_response === null) return '';
            if (is_valid_array($text_response)) {
                return $text_response["choices"][0]["message"]["content"];
            }
            else {
                log_msg("Error in groq request '$url':$json_response", 3);
                return "";
            }
        }
    }

    public function setDone()
    {
        $this->_forcedClose=true;
    }

}
