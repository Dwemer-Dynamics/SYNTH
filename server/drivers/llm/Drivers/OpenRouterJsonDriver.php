<?php

namespace Synth\Drivers\Llm\Drivers;

use Exception;
use Logger;
use Synth\Drivers\Llm\Response\CumulativeMessage;
use Synth\Drivers\Llm\Response\JsonReplyStream;
use SYNTHProtocolCancelled;
use SynthProviderStream;

// Stateful provider for connector rows whose driver is "openrouterjson"; LlmWrapper::legacyConnector() loads it by that name.
// Its open/process/close/fast_request API is what the rest of the server calls.
require_once __DIR__ . '/../../../lib/autoload.php';
require_once dirname(__DIR__, 3) . '/drivers/llm/Native/provider_stream.php';

$enginePath = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR;
require_once($enginePath . "managers/ServerStatus/Native/tokenizer_helper_functions.php");

class OpenRouterJsonDriver
{
    // Values OpenRouter accepts in reasoning.effort and reasoning.mode.
    public const REASONING_EFFORTS = ['none', 'minimal', 'low', 'medium', 'high', 'xhigh'];
    public const REASONING_MODES = ['standard', 'pro'];

    public $primary_handler;
    public $name;

    protected $_functionName;
    protected $_parameterBuff;
    protected $_commandBuffer;
    protected $_numOutputTokens;
    protected $_dataSent;
    protected $_fid;
    protected $_buffer;
    protected $_stopProc;
    // The first finish reason the provider reported in this stream, for managers/PrivateThoughts.
    protected $_privateFinishReason;
    public $_extractedbuffer;
    private ?JsonReplyStream $replyStream = null;
    protected $_rawbuffer;
    protected $_forcedClose=false;
    protected $_is_nanogpt_com;
    protected $_is_mistral_ai;
    protected $_is_streaming;
    protected $_is_reasoning;
    protected $_is_openai;
    protected $_model="";
    protected $_fallback_models;
    protected $_providers_sort;
    protected $_provider_quantizations;
    protected $_providers2ignore;
    protected $_provider_max_price;
    protected $_url;
    protected $_websearch=false;
    protected $_websearch_text="";
    protected $_websearch_index=0;
    protected $_webbackup_func=false;
    protected $_remove_cot;
    protected $_disable_reasoning;
    protected ?array $_pendingContextLog = null;
    protected $_reasoning_config;
    protected $_has_reasoning_metadata;
    protected $_cot_tag_base;
    protected $_output_buffer; 
    protected $_timeout;
    protected $_is_grok;
    protected $_lastStreamedObject;
    protected ?array $_streamUsage = null;
    protected $_lastStreamErrorCode;
    protected $_lastStreamErrorType;
    protected $_lastStreamErrorMessage;
    
    
    public function __construct()
    {
        $this->name="openrouterjson";
        $this->_commandBuffer=[];
        $this->_stopProc=false;
        $this->_extractedbuffer="";
        $this->_buffer="";
        $this->_forcedClose=false;
        $this->_is_nanogpt_com=false;
        $this->_is_mistral_ai=false;
        $this->_model="";
        $this->_fallback_models=null;
        $this->_providers_sort="";
        $this->_provider_quantizations=null;
        $this->_providers2ignore=null;
        $this->_provider_max_price=null;
        $this->_url="";
        $this->_is_streaming=true;
        $this->_is_reasoning=false;
        $this->_remove_cot=true;
        $this->_disable_reasoning=true;
        $this->_reasoning_config=[];
        $this->_has_reasoning_metadata=false;
        $this->_cot_tag_base="think";
        $this->_output_buffer="";
        $this->_timeout=30;
        $this->_is_grok=false;
        $this->_is_openai=false;
        $this->_websearch=false;
        $this->_websearch_text="";
        $this->_websearch_index=0;
        $this->_webbackup_func=false;
        $this->_lastStreamErrorCode=null;
        $this->_lastStreamErrorType="";
        $this->_lastStreamErrorMessage="";
        require_once(dirname(__DIR__) . "/Native/jpd.php");
    }

    protected function captureStreamError($line) {
        $this->_lastStreamErrorCode=null;
        $this->_lastStreamErrorType="";
        $this->_lastStreamErrorMessage="";

        $payload = trim((string)$line);
        if (strpos($payload, "data:") === 0) {
            $payload = trim(substr($payload, 5));
        }

        $decoded = json_decode($payload, true);
        if (!is_array($decoded)) {
            return;
        }
        if (isset($decoded["usage"]) && is_array($decoded["usage"]) && $decoded["usage"] !== []) {
            $this->_streamUsage = $decoded["usage"];
        }
        if (!isset($decoded["error"]) || !is_array($decoded["error"])) {
            return;
        }

        $error = $decoded["error"];
        if (isset($error["code"])) {
            $this->_lastStreamErrorCode = intval($error["code"]);
        }
        if (isset($error["message"])) {
            $this->_lastStreamErrorMessage = (string)$error["message"];
        }
        if (isset($error["metadata"]) && is_array($error["metadata"]) && isset($error["metadata"]["error_type"])) {
            $this->_lastStreamErrorType = (string)$error["metadata"]["error_type"];
        }
    }

    public function getLastStreamErrorCode() {
        return $this->_lastStreamErrorCode;
    }

    public function getLastStreamErrorType() {
        return $this->_lastStreamErrorType;
    }

    public function getLastStreamErrorMessage() {
        return $this->_lastStreamErrorMessage;
    }

    protected function isWebSearchInMessage($s_msg="") {
        $b_res = false;
        if (strlen($s_msg) > 7) {
            $i_pos = stripos($s_msg, "Fallout search");
            if ($i_pos === false) 
                $i_pos = stripos($s_msg, "Search Fallout");
            if ($i_pos === false) 
                $i_pos = stripos($s_msg, "Find knowledge in Fallout");
            $b_res = (!($i_pos === false));
        }
        return $b_res;
    }


    /**
     * Rejects a metadata.reasoning value OpenRouter would refuse or this driver would ignore.
     *
     * @throws \InvalidArgumentException
     */
    public static function validateReasoning(mixed $reasoning, string $where = 'openrouterjson metadata.reasoning'): void
    {
        if ($reasoning === null) {
            return;
        }
        if (!is_array($reasoning) || ($reasoning !== [] && array_is_list($reasoning))) {
            throw new \InvalidArgumentException("{$where} must be an object.");
        }
        $unknown = array_diff(array_keys($reasoning), ['enabled', 'effort', 'max_tokens', 'exclude', 'mode']);
        if ($unknown !== []) {
            throw new \InvalidArgumentException(
                "{$where} has unknown keys: " . implode(', ', $unknown) . '. Use enabled, effort, max_tokens, exclude or mode.'
            );
        }
        foreach (['enabled', 'exclude'] as $flag) {
            if (array_key_exists($flag, $reasoning) && $reasoning[$flag] !== null && !is_bool($reasoning[$flag])) {
                throw new \InvalidArgumentException("{$where}.{$flag} must be true or false.");
            }
        }
        if (array_key_exists('effort', $reasoning) && $reasoning['effort'] !== null
            && (!is_string($reasoning['effort']) || !in_array($reasoning['effort'], self::REASONING_EFFORTS, true))) {
            throw new \InvalidArgumentException("{$where}.effort must be one of: " . implode(', ', self::REASONING_EFFORTS) . '.');
        }
        if (array_key_exists('max_tokens', $reasoning) && $reasoning['max_tokens'] !== null
            && (!is_int($reasoning['max_tokens']) || $reasoning['max_tokens'] < 1)) {
            throw new \InvalidArgumentException("{$where}.max_tokens must be a whole number of at least 1.");
        }
        if (array_key_exists('mode', $reasoning) && $reasoning['mode'] !== null
            && (!is_string($reasoning['mode']) || !in_array($reasoning['mode'], self::REASONING_MODES, true))) {
            throw new \InvalidArgumentException("{$where}.mode must be standard or pro.");
        }
    }

    /**
     * Builds OpenRouter's reasoning object from metadata.reasoning and the reasoning_model flag.
     *
     * @param array<string, mixed>|null $configured
     * @return array<string, bool|int|string>
     */
    public static function buildReasoning(?array $configured, bool $reasoningModel): array
    {
        self::validateReasoning($configured);
        $configured = $configured ?? [];
        $reasoning = [];

        foreach (['enabled', 'exclude'] as $flag) {
            if (is_bool($configured[$flag] ?? null)) {
                $reasoning[$flag] = $configured[$flag];
            }
        }
        if (!array_key_exists('exclude', $reasoning) && $reasoningModel) {
            $reasoning['exclude'] = true;
        }
        if (($reasoning['enabled'] ?? null) === false) {
            return $reasoning;
        }

        $maxTokens = $configured['max_tokens'] ?? null;
        if (is_int($maxTokens) && $maxTokens > 0) {
            $reasoning['max_tokens'] = $maxTokens;
        } elseif (is_string($configured['effort'] ?? null) && in_array($configured['effort'], self::REASONING_EFFORTS, true)) {
            $reasoning['effort'] = $configured['effort'];
        }
        if (is_string($configured['mode'] ?? null) && in_array($configured['mode'], self::REASONING_MODES, true)) {
            $reasoning['mode'] = $configured['mode'];
        }

        return $reasoning;
    }

    /**
     * Extracts metadata.reasoning from CONNECTOR['openrouterjson'] or the active connector row's metadata JSON.
     */
    public static function extractReasoningMetadata(array $connectorConfig, ?array $connectorRow = null): mixed
    {
        if (array_key_exists('reasoning', $connectorConfig)) {
            return $connectorConfig['reasoning'];
        }
        if (array_key_exists('metadata', $connectorConfig)) {
            $meta = $connectorConfig['metadata'];
            if (is_string($meta)) {
                $meta = json_decode($meta, true);
            }
            if (is_array($meta) && array_key_exists('reasoning', $meta)) {
                return $meta['reasoning'];
            }
        }
        if ($connectorRow === null && class_exists('\\Synth\\Bootstrap') && \Synth\Bootstrap::has('SYNTH_CORE_CURRENT_CONNECTOR_DATA')) {
            $current = \Synth\Bootstrap::config('SYNTH_CORE_CURRENT_CONNECTOR_DATA');
            if (is_array($current) && (($current['driver'] ?? 'openrouterjson') === 'openrouterjson')) {
                $connectorRow = $current;
            }
        }
        if (is_array($connectorRow) && array_key_exists('metadata', $connectorRow)) {
            $meta = $connectorRow['metadata'];
            if (is_string($meta)) {
                $meta = json_decode($meta, true);
            }
            if (is_array($meta) && array_key_exists('reasoning', $meta)) {
                return $meta['reasoning'];
            }
        }
        return null;
    }

    /**
     * Resolves and validates the OpenRouter reasoning payload for a connector config and optional row.
     *
     * @return array<string, bool|int|string>|null
     */
    public static function resolveReasoningPayload(array $connectorConfig, ?array $connectorRow = null): ?array
    {
        $configured = self::extractReasoningMetadata($connectorConfig, $connectorRow);
        self::validateReasoning($configured);
        $reasoningModel = filter_var($connectorConfig['reasoning_model'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $built = self::buildReasoning(is_array($configured) ? $configured : null, $reasoningModel);
        return $built === [] ? null : $built;
    }

    protected function isReasoningModel($s_model="") { //recognize a reasoning model that can hide <think> cot part with dedicated parameters
        $b_res = false;
        if (strlen($s_model) > 0) {
            $i_pos = stripos($s_model, "deepseek-r"); 
            if ($i_pos === false) 
                $i_pos = stripos($s_model, "qwq-32b"); 
            if ($i_pos === false) 
                $i_pos = stripos($s_model, "qwq-max");
            if ($i_pos === false) 
                $i_pos = stripos($s_model, "-thinking");
            if ($i_pos === false) 
                $i_pos = stripos($s_model, ":thinking");
            if ($i_pos === false) 
                $i_pos = stripos($s_model, "-reasoning");
            if ($i_pos === false) 
                $i_pos = stripos($s_model, "grok-3-mini"); 
            if ($i_pos === false) 
                $i_pos = stripos($s_model, "sonar-deep-research");
            if ($i_pos === false) 
                $i_pos = stripos($s_model, "r1-1776");
            if ($i_pos === false) 
                $i_pos = stripos($s_model, "dolphin3.0-r1-mistral");
            if ($i_pos === false) 
                $i_pos = stripos($s_model, "aion-1.0");
            if ($i_pos === false) 
                $i_pos = stripos($s_model, "reka-flash-3");
            if ($i_pos === false) 
                $i_pos = stripos($s_model, "olympiccoder-");
            if ($i_pos === false) 
                $i_pos = stripos($s_model, "MAI-DS-R1");
            if ($i_pos === false) 
                $i_pos = stripos($s_model, "qwen3-235b-a22b");
            if ($i_pos === false) 
                $i_pos = stripos($s_model, "qwen3-30b-a3b");
            if ($i_pos === false) 
                $i_pos = stripos($s_model, "qwen3-32b");
            if ($i_pos === false) 
                $i_pos = stripos($s_model, "openai/o3");
            if ($i_pos === false) 
                $i_pos = stripos($s_model, "openai/o4");
            if ($i_pos === false) 
                $i_pos = stripos($s_model, "openai/o1");
            if ($i_pos === false) 
                $i_pos = stripos($s_model, "openai/gpt-oss-120b");
            if ($i_pos === false) 
                $i_pos = stripos($s_model, "openai/gpt-oss-20b");
            if ($i_pos === false) 
                $i_pos = stripos($s_model, "gpt-5-mini");
            //openai/gpt-5-nano ???
            if ($i_pos === false) { //openai/gpt-5
                if (($s_model == "openai/gpt-5")) {
                    $i_pos = 9;
                }
            }
            $b_res = (!($i_pos === false));
        }
        return $b_res;
    }

    protected function isOpenAIModel($s_model="") { //OpenAI models have different parameters
        $b_res = false;
        if (strlen($s_model) > 0) {
            // OpenRouter models
            $i_pos = stripos($s_model, "openai/o1");
            if ($i_pos === false) 
                $i_pos = stripos($s_model, "openai/gpt-5");
            if ($i_pos === false) 
                $i_pos = stripos($s_model, "openai/gpt-oss-120b");
            if ($i_pos === false) 
                $i_pos = stripos($s_model, "openai/gpt-oss-20b");
            if ($i_pos === false) 
                $i_pos = stripos($s_model, "openai/o3");
            if ($i_pos === false) 
                $i_pos = stripos($s_model, "openai/o4-mini");
            // Nano-GPT models
            if ($i_pos === false) 
                $i_pos = stripos($s_model, "azure-o1");
            if ($i_pos === false) 
                $i_pos = stripos($s_model, "azure-o3");
            // OpenAI model names
            if ($i_pos === false) { 
                if (($s_model == "o1") || ($s_model == "o1-mini") || ($s_model == "o1-preview") || 
                    ($s_model == "o3") || (strpos($s_model, "o3-mini") === 0) || (strpos($s_model, "o3-pro") === 0) || 
                    (strpos($s_model, "o4-mini") === 0)) {
                    $i_pos = 9;
                }
            }
            $b_res = (!($i_pos === false));
        }
        //Logger::debug("[OPENROUTER] is openai $s_model / $i_pos ". ($b_res ? "Y" : "N") ); //debug
        return $b_res;
    }

    protected function normalizeOpenRouterModel($s_model="") {
        $normalizedModel = trim((string)$s_model);
        if ($normalizedModel === "") {
            return $normalizedModel;
        }

        $deprecatedModels = [
            "mistralai/ministral-8b" => "mistralai/ministral-8b-2512",
        ];

        if (isset($deprecatedModels[$normalizedModel])) {
            $replacementModel = $deprecatedModels[$normalizedModel];
            Logger::info("openrouterjson: remapping deprecated model {$normalizedModel} to {$replacementModel}");
            return $replacementModel;
        }

        return $normalizedModel;
    }

    protected function normalizeOpenRouterModelList($models) {
        if (!is_array($models)) {
            return $models;
        }

        $normalizedModels = [];
        foreach ($models as $model) {
            $normalizedModel = $this->normalizeOpenRouterModel($model);
            if ($normalizedModel !== "") {
                $normalizedModels[] = $normalizedModel;
            }
        }

        return $normalizedModels;
    }
   
    protected function init_connector($customParms) {
        $this->_url = (isset(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["url"])) ? \Synth\Bootstrap::config("CONNECTOR")[$this->name]["url"] : "";
        if (strlen($this->_url) < 6)
            Logger::error("{$this->name} connector - missing url!");

        $this->_remove_cot = (isset(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["remove_chain_of_thought"])) ? \Synth\Bootstrap::config("CONNECTOR")[$this->name]["remove_chain_of_thought"] : true;
        $this->_disable_reasoning = (\Synth\Bootstrap::config("CONNECTOR")[$this->name]["disable_model_reasoning"] ?? true);

        $default_model = 'meta-llama/llama-3.3-70b-instruct';

        $s_fallback = trim(\Synth\Bootstrap::config("CONNECTOR")[$this->name]["fallback_models"] ?? ""); //"google/gemini-2.0-flash-001,google/gemini-2.5-flash-lite,meta-llama/llama-4-scout"
        if (strlen($s_fallback) > 1)
            $this->_fallback_models = $this->normalizeOpenRouterModelList(explode(",",$s_fallback)); 

        $this->_providers_sort = strtolower(trim(\Synth\Bootstrap::config("CONNECTOR")[$this->name]["providers_sort"] ?? ""));

        $s_providers2ignore = trim(\Synth\Bootstrap::config("CONNECTOR")[$this->name]["providers_to_ignore"] ?? ""); //"Nebius AI Studio, Together, Infermatic";
        if (strlen($s_providers2ignore) > 1)
            $this->_providers2ignore = explode(",", $s_providers2ignore);
        
        $s_quantizations = trim(\Synth\Bootstrap::config("CONNECTOR")[$this->name]["provider_quantizations"] ?? "");  //'fp8,fp16,bf16,fp32,unknown';
        if (strlen($s_quantizations) > 1)
            $this->_provider_quantizations = explode(",", $s_quantizations); 

        $f_max_price_prompt = floatval(\Synth\Bootstrap::config("CONNECTOR")[$this->name]["provider_max_price_input"] ?? 0.0); //0.50
        $f_max_price_completition = floatval(\Synth\Bootstrap::config("CONNECTOR")[$this->name]["provider_max_price_output"] ?? 0.0); //2.99
        if ($f_max_price_completition < 0.001 )
            $f_max_price_completition = 0.0;
        if ($f_max_price_prompt < 0.001 )
            $f_max_price_prompt = 0.0;
        else {
            if ($f_max_price_completition < 0.001 )
                $f_max_price_completition = 9999.0;
            $this->_provider_max_price = ['prompt' => $f_max_price_prompt, 'completion' => $f_max_price_completition];
        }

        $this->_is_nanogpt_com = (stripos($this->_url, "nano-gpt.com") > 0 ); //https://nano-gpt.com/api/v1/chat/completions
        if ($this->_is_nanogpt_com) {    
            $default_model = 'meta-llama/llama-4-scout';
        } else {
            $this->_is_mistral_ai = (stripos($this->_url, "mistral.ai") > 0 ); //https://api.mistral.ai/v1/chat/completions
            if ($this->_is_mistral_ai)    
                $default_model = 'mistral-small-latest';
        }

        $this->_model = \Synth\Bootstrap::config("CONNECTOR")[$this->name]["model"] ?? $default_model;
        
        // We shoud be able to overwrite model.
        $this->_model = isset($customParms["model"]) ?$customParms["model"] :  $this->_model;
        $this->_model = $this->normalizeOpenRouterModel($this->_model);

        $this->_is_grok = (stripos($this->_model, "grok") > 0 ); 
        $this->_is_openai = $this->isOpenAIModel($this->_model);
        
        $this->_is_reasoning = \Synth\Bootstrap::config("CONNECTOR")[$this->name]["reasoning_model"] ?? false;  
        if (!$this->_is_reasoning)
            $this->_is_reasoning = $this->isReasoningModel($this->_model); // check if resoning model, use list of known reasoning models
        
        $connectorCfg = \Synth\Bootstrap::config("CONNECTOR")[$this->name] ?? [];
        $connectorCfg = is_array($connectorCfg) ? $connectorCfg : [];
        $reasoningFlag = filter_var($connectorCfg["reasoning_model"] ?? false, FILTER_VALIDATE_BOOLEAN);
        $rawReasoning = self::extractReasoningMetadata($connectorCfg);
        self::validateReasoning($rawReasoning);
        $this->_has_reasoning_metadata = is_array($rawReasoning);
        $this->_reasoning_config = self::buildReasoning(is_array($rawReasoning) ? $rawReasoning : null, $reasoningFlag);
        if ($this->_has_reasoning_metadata) {
            $this->_is_reasoning = true;
        }
        $this->_timeout = intval(($this->_is_reasoning) ? 90 : 30); // reasoning models could think more than 2 minutes
    }   
    
    private function resetReply(): void
    {
        $this->_privateFinishReason=null;
        $this->replyStream = null;
        $this->_buffer = $this->_extractedbuffer = $this->_output_buffer = "";
        $this->_commandBuffer = [];
        $this->_forcedClose = false;
        $this->_pendingContextLog = null;
        $this->_lastStreamedObject = null;
        $this->_streamUsage = null;
        // Timeout state belongs to this stream, including reused PHP workers.
        \Synth\Bootstrap::set('patch_openrouter_timeout', time());
    }

    public function open($contextData, $customParms)
    {

        $this->init_connector($customParms);
        $this->resetReply();
        if (isset($customParms["model"])) {
            $customParms["model"] = $this->normalizeOpenRouterModel($customParms["model"]);
        }
        if (isset($customParms["models"])) {
            $customParms["models"] = $this->normalizeOpenRouterModelList($customParms["models"]);
        }

        $MAX_TOKENS=intval((isset(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["max_tokens"]) ? \Synth\Bootstrap::config("CONNECTOR")[$this->name]["max_tokens"] : 48));


        /***
            In the realm of perfection, the demand to tailor context for every language model would be nonexistent.

                                                                                                Tyler, 2023/11/09
        ****/
        
        if (isset(\Synth\Bootstrap::config('FEATURES')["MEMORY_EMBEDDING"]["ENABLED"]) && \Synth\Bootstrap::config("FEATURES")["MEMORY_EMBEDDING"]["ENABLED"] && \Synth\Bootstrap::has('MEMORY_STATEMENT') ) {
            foreach ($contextData as $n=>$contextline)  {
                if (is_array($contextline) && isset($contextline["content"])) {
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
            synthEnsureNarratorJsonResponseState('OPENROUTERJSON');
        }

        if (\Synth\Bootstrap::has('FUNCTIONS_ARE_ENABLED') && \Synth\Bootstrap::config("FUNCTIONS_ARE_ENABLED")) {
            $contextData[0]["content"].=\Synth\Bootstrap::config("COMMAND_PROMPT");
        }
        
        if (\Synth\Bootstrap::has('PATCH_PROMPT_ENFORCE_ACTIONS') && \Synth\Bootstrap::config("PATCH_PROMPT_ENFORCE_ACTIONS")) {
            $prefix=((string)\Synth\Bootstrap::config('COMMAND_PROMPT_ENFORCE_ACTIONS'));
        } else {
            $prefix="";
        }

        if (\Synth\Bootstrap::has('SYNTH_SPEECHSTYLE') && (!empty(\Synth\Bootstrap::config('SYNTH_SPEECHSTYLE')))) {
            $speechReinforcement="Use <speech_style> for reference.";
        } else
            $speechReinforcement="";

        $contextData[]=[
            'role' => 'user',
            'content' => "{$prefix}. $speechReinforcement \nUse ONLY this JSON object to give your answer. Do not send any other characters outside of this JSON structure: \n".json_encode(\Synth\Bootstrap::config("responseTemplate"))
        ];
        $pb=[];
        $pb["user"]="";
        $pb["system"]="";
        
        $contextDataOrig=array_values(synth_provider_dialogue_context($contextData));
        $lastrole="";
        $assistantAppearedInhistory=false;
        $lastTargetBuffer="";
        $assistantRoleBuffer="";
        $n_ctxsize = sizeof($contextDataOrig); 
        $this->_webbackup_func = \Synth\Bootstrap::config("FUNCTIONS_ARE_ENABLED") ?: false;

        foreach ($contextDataOrig as $n=>$element) {
            
            if (!is_array($element)) {
                Logger::debug("$n=>$element was not an array");
                continue;

            }

            if (isset($element["content"]) && ($element["role"]!="tool") && ($element["role"]!="system") && ($n < ($n_ctxsize-2)) && ($n > ($n_ctxsize-6)) ) { // start online search request check
                //$s_msg = $element["content"];
                $i_pos = $this->isWebSearchInMessage($element["content"]); //check search trigger

                if ($this->_websearch && ($this->_websearch_index < $n) && ($element["role"] == "user")) {
                    if($i_pos === false) {
                        if (strpos($element["content"], "##") === false) { //is not memory mark
                            $this->_websearch = false; //previous web search was found in context history, do not repeat the search 
                            \Synth\Bootstrap::set('FUNCTIONS_ARE_ENABLED', $this->_webbackup_func);
                            Logger::debug("online FALSE, {$n}/{$n_ctxsize} line: ".$element["content"]);
                        }
                    }
                }

                if(!($i_pos === false)) { // found search trigger
                    $this->_websearch_text = $element["content"];
                    $this->_websearch_index = $n;
                    $this->_websearch = true;
                    \Synth\Bootstrap::set('FUNCTIONS_ARE_ENABLED', false);
                    \Synth\Bootstrap::setPath('FEATURES', ["MEMORY_EMBEDDING", "ENABLED"], false);
                    Logger::debug("online TRUE, {$n}/{$n_ctxsize} src: " . $this->_websearch_text);
                }
            } // --- end online search 
            
            if ($n>=($n_ctxsize-1) && $element["role"]!="tool") {
                // Last element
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
                    } else {
                        $pb["system"].="\n".$element["content"]."\n";
                    }
                    $contextDataCopy[]=$element;
                    
                } else if ($element["role"]=="user") {
                    if (empty($element["content"])) {
                        Logger::debug("Empty element[content]".__FILE__." ".__LINE__);
                        //unset($contextData[$n]);
                    } else
                        $contextDataCopy[]=$element;
                    
                    $pb["system"].=trim($element["content"])."\n";
                    
                } else if ($element["role"]=="assistant") {
                    $assistantAppearedInhistory=true;
                    $dialogueTarget=extractDialogueTarget($element["content"]) ?? "none"; // moved here to be available in tool_calls 
                    if (isset($element["tool_calls"])) {
                        $pb["system"].=(\Synth\Bootstrap::config('SYNTH_NAME') . " issued ACTION {$element["tool_calls"][0]["function"]["name"]}");
                        $lastAction=(\Synth\Bootstrap::config('SYNTH_NAME') . " issued ACTION {$element["tool_calls"][0]["function"]["name"]} {$element["tool_calls"][0]["function"]["arguments"]}");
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
                        
                        // Seems we were missing this case
                        if (isset($assistantRoleBuffer) && !empty($assistantRoleBuffer)) {
                            $contextDataCopy[]=[
                                "role"=>"assistant",
                                "content"=>synth_provider_dialogue_history(strval(\Synth\Bootstrap::config("SYNTH_NAME")), strval($lastTargetBuffer), $assistantRoleBuffer)
                                
                            ];
                            $lastTargetBuffer="";
                            $assistantRoleBuffer="";
                            $lastrole=$element["role"];

                        }                        
                        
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
                            //error_log("#### ".$element["content"]);
                            $pb["system"].=$element["content"]."\n";
                            //$dialogueTarget=extractDialogueTarget($element["content"]); // moved up
                            // Trying to provide examples
                            if (true) {
                                $assistantRoleBuffer.=$dialogueTarget["cleanedString"];                                
                                $lastTargetBuffer=$dialogueTarget["target"];
                                unset($contextData[$n]);
                                /*
                                $contextData[$n]=[
                                    "role"=>"assistant",
                                    "content"=>"{\"character\": \"{\Synth\Bootstrap::config("SYNTH_NAME")}\", \"listener\": \"{$dialogueTarget["target"]}\", \"mood\": \"\", \"action\": \"Talk\",\"target\": \"\", \"message\":\"".trim($dialogueTarget["cleanedString"])."\"}"
                                    
                                ];
                                */

                            } else {
                                
                                $contextData[$n]=[
                                        "role"=>"assistant",
                                        "content"=>("{\"character\": \"" . \Synth\Bootstrap::config('SYNTH_NAME') . "\", \"listener\": \"{$dialogueTarget["target"]}\", \"mood\": \"\", \"action\": \"Talk\",\"target\": \"\", \"message\":\"").trim($dialogueTarget["cleanedString"])."\"}"
                                        
                                    ];
                            }
                        }
                    }
                    
                } else if ($element["role"]=="tool") {
                    
                        if (!empty($element["content"]) || isset($element['_synth_action_status'])) {
                            $pb["system"].=$element["content"]."\n";
                            
                           
                             \Synth\Bootstrap::set('PATCH_STORE_FUNC_RES_ACTION', $localFuncCodeName);
                             if (!isset($element['_synth_action_status']) && strpos($element["content"],"Error")===0) {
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
                            //unset($contextData[$n]);
                        }
                            
                }
                
            }

            

            // 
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
            $contextDataCopy[]= ["role"=>"assistant","content"=>\Synth\Bootstrap::config("PATCH")["PREAPPEND"]];
        }
        
        $contextData=$contextDataCopy;
        
        if (!$assistantAppearedInhistory) { // is this still needed?
            
            if (\Synth\Bootstrap::has('SYNTH_NO_EXAMPLES') && \Synth\Bootstrap::config("SYNTH_NO_EXAMPLES")) {
                $contextExamples=[];
            } else {
                // EXAMPLES
                $contextExamples[]= [
                    'role' => 'user', 
                    'content' => synthBuildNarratorContextLine((\Synth\Bootstrap::config('PLAYER_NAME') . " looks at " . \Synth\Bootstrap::config('SYNTH_NAME')))
                ];
                
                $contextExamples[]= [
                    "role"=>"assistant",
                    "content"=>synth_provider_dialogue_history(strval(\Synth\Bootstrap::config("SYNTH_NAME")), strval(\Synth\Bootstrap::config("PLAYER_NAME")), "What are you looking at?", "Talk", "default")
                        
                ];
                
                $finalContextDataWithExamples=[];
                $examplesInserted = false;
                foreach ($contextData as $n=>$final) {
                    if (!$examplesInserted && $final["role"]=="system") {
                        $finalContextDataWithExamples[]=$final;
                        foreach ($contextExamples as $example)
                            $finalContextDataWithExamples[]=$example;
                        $examplesInserted = true;
                    }
                    else
                        $finalContextDataWithExamples[]=$final;
                }
               
                $contextData=$finalContextDataWithExamples;
            }        
        }

        $temperature = floatval((\Synth\Bootstrap::config("CONNECTOR")[$this->name]["temperature"]) ? : 0.7);
        if ($temperature < 0.0) $temperature = 0.0;
        else if ($temperature > 2.0) $temperature = 2.0; 

        $presence_penalty = floatval((\Synth\Bootstrap::config("CONNECTOR")[$this->name]["presence_penalty"]) ? : 0.0);
        if ($presence_penalty < -2.0) $presence_penalty = -2.0;
        else if ($presence_penalty > 2.0) $presence_penalty = 2.0; 

        $frequency_penalty = floatval((\Synth\Bootstrap::config("CONNECTOR")[$this->name]["frequency_penalty"]) ? : 0.0); 
        if ($frequency_penalty < -2.0) $frequency_penalty = -2.0;
        else if ($frequency_penalty > 2.0) $frequency_penalty = 2.0; 

        $repetition_penalty = floatval((\Synth\Bootstrap::config("CONNECTOR")[$this->name]["repetition_penalty"]) ? : 0.0);
        if ($repetition_penalty < 0.0) $repetition_penalty = 0.0;
        else if ($repetition_penalty > 2.0) $repetition_penalty = 2.0; 

        $top_p = floatval((\Synth\Bootstrap::config("CONNECTOR")[$this->name]["top_p"]) ? : 1.0);
        if ($top_p > 1) $top_p = 1.0;
        else if ($top_p < 0.0) $top_p = 0.0; 

        $min_p = floatval((\Synth\Bootstrap::config("CONNECTOR")[$this->name]["min_p"]) ? : 0.0);
        if ($min_p > 1) $min_p = 1.0;
        else if ($min_p < 0.0) $min_p = 0.0; 

        $top_a = floatval((\Synth\Bootstrap::config("CONNECTOR")[$this->name]["top_a"]) ? : 0.0);
        if ($top_a > 1) $top_a = 1.0;
        else if ($top_a < 0.0) $top_a = 0.0; 

        $top_k = intval((\Synth\Bootstrap::config("CONNECTOR")[$this->name]["top_k"]) ? : 0);
        if ($top_k < 0) $top_k = 0; 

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
            'stream' => $this->_is_streaming, 
            'max_tokens' => $MAX_TOKENS,
            'temperature' => $temperature, 
            'top_k' => $top_k,
            'top_p' => $top_p, 
            'min_p' => $min_p,
            'top_a' => $top_a,
            'presence_penalty' => $presence_penalty, 
            'frequency_penalty' => $frequency_penalty, 
            'repetition_penalty' => $repetition_penalty,
            'stop'=>[
                    'USER',
                ],
            'transforms'=>[]
        );

        foreach (synthGetEnabledConnectorExtraParameters(\Synth\Bootstrap::config("CONNECTOR")[$this->name] ?? []) as $k => $v) {
                $data[$k]=$v;
        }
        
        if (\Synth\Bootstrap::config("CONNECTOR")[$this->name]["ENFORCE_JSON"]) {
            if (isset(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["json_schema"]) && \Synth\Bootstrap::config("CONNECTOR")[$this->name]["json_schema"]) {
                $data["response_format"]=\Synth\Bootstrap::config("structuredOutputTemplate");
            } else {
                $data["response_format"]=["type"=>"json_object"];
            }
        }
        
        // Add Google safety settings if block_none is enabled in metadata (for Google models via OpenRouter)
        if (isset(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["block_none"]) && \Synth\Bootstrap::config("CONNECTOR")[$this->name]["block_none"]) {
            // Only add safety settings if this is a Google/Gemini model
            if (preg_match('/google|gemini/i', $this->_model)) {
                $data["safety_settings"] = [
                    ["category" => "HARM_CATEGORY_HARASSMENT", "threshold" => "BLOCK_NONE"],
                    ["category" => "HARM_CATEGORY_HATE_SPEECH", "threshold" => "BLOCK_NONE"],
                    ["category" => "HARM_CATEGORY_SEXUALLY_EXPLICIT", "threshold" => "BLOCK_NONE"],
                    ["category" => "HARM_CATEGORY_DANGEROUS_CONTENT", "threshold" => "BLOCK_NONE"]
                ];
            }
        }
            
        if ($this->_is_reasoning) { // add parameter to hide <think> content

            if (!(stripos($this->_model, "x-ai/grok-4.1-fast") === false)) { //x-ai/grok-4.1-fast
                $data["reasoning"] = array ('exclude' => true, 'enabled' => false); // disable reasoning by default, if _disable_reasoning = false, will be overwritten below
            }
            
            //$data["reasoning"] = array ('exclude' => true, 'enabled' => true); // exclude = true - Use reasoning but don't include it in the response; enabled = false - do not use reasoning
            if ($this->_disable_reasoning)
                $data["reasoning"] = array ('exclude' => true, 'enabled' => false); // default value, CoT removed, resoning disabled, fast response
            else
                $data["reasoning"] = array ('exclude' => true, 'enabled' => true); // CoT removed, resoning enabled, slow
            
            //Logger::debug("[OPENROUTER]  Excluding reasoning");
            //$data["reasoning"] = array ('exclude' => true, 'effort' => 'low'); // reduce reasoning tokens - OpenAI
            //$data["reasoning"] = array ('exclude' => true, 'max_tokens' => 64 ); // reduce reasoning tokens - Anthropic 
            //Logger::debug("reasoning " . $this->_model);
            if (!(stripos($this->_model, "qwen3-") === false)) {//qwen3
                $data["enable_thinking"] = false;
            } elseif (stripos($this->_model, "grok-3-mini") != false) {//grok-3-mini needs reasoning and cannot be disabled
                $data["reasoning"]["enabled"] = true;
            } elseif (stripos($this->_model, "qwen3-235b-a22b-thinking-2507") != false) {//qwen/qwen3-235b-a22b-thinking-2507 needs reasoning cand cannot be disabled
                $data["reasoning"]["enabled"] = true;
            } elseif ($this->_model=="x-ai/grok-4") {// needs reasoning and cannot be disabled 
                $data["reasoning"]["enabled"] = true;
            } elseif ($this->_model=="google/gemini-3-pro-preview") {// needs reasoning and cannot be disabled 
                $data["reasoning"] = array ('exclude' => true, 'enabled' => true, 'effort' => 'low');
            }   
        }
        
        if ($this->_is_mistral_ai) { // Mistral AI API does not support penalty params
            unset($data["presence_penalty"]); 
            unset($data["frequency_penalty"]);
        } elseif ($this->_is_grok) { //Argument not supported on this model: stop
            unset($data["stop"]); 
        } elseif ($this->_is_openai) {
            // OpenAI models use max_completion_tokens
            //Logger::debug("[OPENROUTER] Excluding reasoning this->_is_openai");
            $data['max_completion_tokens'] = $MAX_TOKENS;
            unset($data['max_tokens']); 
            if ($this->_is_reasoning) {
                $data["reasoning"] = array ('exclude' => true, 'effort' => 'low'); // reduce reasoning tokens - OpenAI
            }
        }

        if ($this->_has_reasoning_metadata) {
            if ($this->_reasoning_config !== []) {
                $data["reasoning"] = $this->_reasoning_config;
            } else {
                unset($data["reasoning"]);
            }
            unset($data["enable_thinking"]);
        } elseif ($this->_reasoning_config !== []) {
            $data["reasoning"] = $this->_reasoning_config;
        }

        if ($MAX_TOKENS<1) {
            unset($data["max_completion_tokens"]); 
            unset($data["max_tokens"]); 
        }

        if (!empty(\Synth\Bootstrap::config('CONNECTOR')["openrouterjson"]["PROVIDER"])) {
            $providers=explode(",",\Synth\Bootstrap::config("CONNECTOR")["openrouterjson"]["PROVIDER"]);
            $data["provider"]=["order"=>$providers];
        } 

        if (isset($this->_fallback_models) && (is_array($this->_fallback_models)) && (count($this->_fallback_models) > 0)) {
            $data['models'] = $this->_fallback_models;
        }

        if (isset($this->_providers_sort) && (in_array($this->_providers_sort,['price','throughput','latency']))) {
            $data['provider']['sort'] = $this->_providers_sort; 
        }

        if (isset($this->_providers2ignore) && (is_array($this->_providers2ignore)) && (count($this->_providers2ignore) > 0)) {
            $data['provider']['ignore'] = $this->_providers2ignore; 
        }

        if (isset($this->_provider_quantizations) && (is_array($this->_provider_quantizations)) && (count($this->_provider_quantizations) > 0)) {
            $data['provider']['quantizations'] = $this->_provider_quantizations; 
        }

        if (isset($this->_provider_max_price) && (is_array($this->_provider_max_price)) && (count($this->_provider_max_price) == 2)) {
            $json_price = json_encode($this->_provider_max_price); 
            if (isset($json_price))
                $data['provider']['max_price'] = json_decode($json_price);
        }
        
        if ($this->_websearch) { // online search request 

            $sx = $this->_model;
            if (strpos($sx, ":online") === false) 
                $sx = $sx . ":online";   
            $this->_model = $sx;

            $data["model"] = $this->_model;
            
            $search_text = $this->_websearch_text;
            $target = "";
            $i_pos = strpos($search_text, ":");
            if (!($i_pos === false)) {
                $target = substr($this->_websearch_text, 0, $i_pos);
                $search_text = substr($this->_websearch_text,strlen($target)+1);
                $search_text = preg_replace(
                    '/\s*\(\s*(?:(?:talking|whispering|shouting|speaking\s+privately)\s+to|speaking\s+loudly\s+to)\s+[^()]+(?:\s+from\s+far\s+away)?\s*\)\s*$/i',
                    '',
                    $search_text
                );
            }
            if (stripos($search_text, "Fallout") === false) 
                $s_prefix = "Fallout lore ";
            else
                $s_prefix = "";

            $data["response_format"] = array ('type' => 'json_object');
            $data["stream"] = true;

            $data["messages"] = array(); //clean everything 
            $data["messages"] = [
                ['role' => 'system', 
                 'content' => "" // "Role-play in Fallout universe. "
                 ."You are an expert with extensive knowledge about Fallout lore focusing on puzzle solutions, quests, places and people." 
                 ." Use web sources like gamerant.com, fallout.wiki, fallout.fandom.com, gaming.stackexchange.com and avoid video sources like youtube.com "
                ],
                ['role' => 'user',
                 'content' => $s_prefix . trim($search_text)
                ],
                ['role' => 'user',
                 'content' => trim(" {$speechReinforcement} Always use this JSON object to give your answer: ".json_encode(\Synth\Bootstrap::config("responseTemplate"), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ))
                ]
            ];

            $data["plugins"] = array();
            $data["plugins"] = [
                ['id' => 'web', 
                 'search_prompt' => "Search the web to find relevant information related to Fallout universe. "
                    . "Include relevant search results to provide most informative response. "
                    . "Write your answer from first person point of view. "
                    //. "IMPORTANT: avoid markdown and any text formatting, lists, numbered lists, step by step instructions. " 
                    . "Never mention web sources. ", // production
                 'max_results' => 2 
                ]
            ];

        } // --- end online search request

        foreach (synthGetEnabledConnectorExtraParameters(\Synth\Bootstrap::config("CONNECTOR")[$this->name] ?? []) as $k => $v) {
                $data[$k]=$v;
        }

        if (stripos($data["model"], "openai/gpt-5-nano")===0) {
            unset($data["temperature"]);
            unset($data["top_p"]);
        }


        \Synth\Bootstrap::setAt('DEBUG_DATA', "full", ($data));

        // Defer context_sent_to_llm.log until after HTTP stream open/close so var_export/disk I/O never stalls llm_sent.
        $this->_pendingContextLog = $data;

        $headers = array(
            'Content-Type: application/json',
            ("Authorization: Bearer " . \Synth\Bootstrap::config('CONNECTOR')[$this->name]["API_KEY"]),
            "HTTP-Referer:  https://dwemerdynamics.com/",
            "X-Title: Dwemer Dynamics"
        );

        $data["usage"]=["include"=>true];

        $timeout = max(intval((\Synth\Bootstrap::config("HTTP_TIMEOUT")) ?? 30), $this->_timeout);
        $options = array(
            'http' => array(
                'follow_location' => 0,
                'method' => 'POST',
                'header' => implode("\r\n", $headers),
                'content' => json_encode($data),
                'timeout' => $timeout, 
                "ignore_errors" => true
            )
        );

        $context = stream_context_create($options);
        
        $this->primary_handler = $this->send($this->_url, $context);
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
            $status_code = $this->getHttpStatusCode();
            if ($status_code >= 300) {
                try {
                    // An injected sender can supply its own response metadata outside synth_provider_open().
                    synth_provider_assert_access($status_code, $this->primary_handler);
                    $response = synth_provider_contents($this->primary_handler);
                    //$error_message = "Request to openrouterjson connector failed: {$status_line}.\nResponse body: {$response}";
                    $error_message = "Request to openrouterjson connector failed: {$status_code}.\n Response body: {$response}.\n model: {$this->_model}";
                    trigger_error($error_message, E_USER_WARNING);

                    if (\Synth\Bootstrap::db()) {
                        $auditRecord = array(
                            'request' => json_encode($data),
                            'result' => $error_message,
                            'connector'=>$this->name,
                            'url'=>$this->_url
                        );
                        $decodedError = is_string($response) ? json_decode($response, true) : null;
                        if (is_array($decodedError) && isset($decodedError['usage']) && is_array($decodedError['usage']) && $decodedError['usage'] !== []) {
                            $auditRecord['usage'] = json_encode($decodedError['usage']);
                        }
                        (new \Synth\Core\DbManager\Dao\ProviderAuditDao(\Synth\Bootstrap::db()))->record($auditRecord);
                    }

                    $this->close();
                    $this->primary_handler=false;
                    return null;
                } finally {
                    $this->flushContextSentLog();
                }
            } else  {
                // Will do later
                /*
                if (\Synth\Bootstrap::config("db")) {
                    \Synth\Bootstrap::config("db")->insert(
                    'core_audit_request',
                    array(
                        'request' => json_encode($data),
                        'result' => "Ok",
                        'connector'=>$this->name,
                        'url'=>$this->_url
                    ));
                }
                */
            }
        }

        $this->_dataSent=json_encode($data);    // Will use this data in tokenizer.
        $this->_rawbuffer="";
        file_put_contents(dirname(__DIR__, 3) . "/log/output_from_llm.log","\n== ".date(DATE_ATOM)." START\n\n", FILE_APPEND);
        return true;


    }

    public function send($url, $context) {
        if (\Synth\Bootstrap::has('mockConnectorSend')) {
            return call_user_func(\Synth\Bootstrap::config('mockConnectorSend'), $url, $context);
        }
        return synth_provider_open($url, $context);
    }

    public function getHttpStatusCode() {
        if (\Synth\Bootstrap::has('mockConnectorResponseMetaData')) {
            $responseInfo = call_user_func(\Synth\Bootstrap::config('mockConnectorResponseMetaData'));
        } else {
            $responseInfo = synth_provider_metadata($this->primary_handler);
        }

        $headers = $responseInfo['wrapper_data'] ?? [];
        foreach (array_reverse($headers) as $header) {
            if (preg_match('~^HTTP/\S+\s+(\d{3})\b~i', $header, $matches)) return (int)$matches[1];
        }
        return null;
    }
    

    public function process()
    {
        // Seed the parser before appending the first provider chunk; never overwrite that chunk.
        if (isset(\Synth\Bootstrap::config('PATCH')["PREAPPEND"])) {
            $this->_buffer = \Synth\Bootstrap::config("PATCH")["PREAPPEND"];
            \Synth\Bootstrap::unsetPath('PATCH', ["PREAPPEND"]);
        }

        if (!\Synth\Bootstrap::has('patch_openrouter_timeout'))
            \Synth\Bootstrap::set('patch_openrouter_timeout', time());

        if ((time()-\Synth\Bootstrap::config("patch_openrouter_timeout"))>60) {
            $this->_forcedClose = true;
            return -1;
        }
        $line = $this->primary_handler ? synth_provider_line($this->primary_handler) : false;
        $this->replyStream ??= new JsonReplyStream();
        $data = $this->replyStream->event($this->primary_handler, $line, true);
        if ($data === false) {
            $this->captureStreamError($line);
            $this->_forcedClose = true;
            return -1;
        }
        
        file_put_contents(dirname(__DIR__, 3) . "/log/debugStream.log", \Synth\Drivers\Llm\Logging\PrivateReplyAudit::streamChunk((string)$line), FILE_APPEND);
        $this->_rawbuffer.=$line;
        if ($this->_privateFinishReason === null && isset($data["choices"][0]["finish_reason"]) && is_string($data["choices"][0]["finish_reason"])) {
            $this->_privateFinishReason = $data["choices"][0]["finish_reason"];
        }

        if (isset($data["usage"]) && is_array($data["usage"]) && $data["usage"] !== []) {
            $this->_streamUsage = $data["usage"];
        }
        $content = $data["choices"][0]["delta"]["content"] ?? "";
        if (!is_string($content)) {
            $this->_forcedClose = true;
            return -1;
        }
        if ($content !== "") {
            $this->_buffer .= $content;
            $this->_lastStreamedObject = $data;
        }

        $finalData = $this->replyStream->snapshot((string)$this->_buffer, $this->isDone(), $this->_extractedbuffer);
        if ($finalData === false) {
            $this->_forcedClose = true;
            return -1;
        }
        if (!isset($finalData["message"])) return "";
        if (($finalData["action"] ?? "") === "Inspect") return "";
        $mangledBuffer = CumulativeMessage::takeDelta($finalData, $this->_extractedbuffer);
        if ($mangledBuffer === null) return "";
        if (isset($finalData["listener"])) {
            if (isset($finalData["action"])&&($finalData["action"]=="Talk")&& lazyEmpty($finalData["listener"]) && !lazyEmpty($finalData["target"] ?? ""))
                \Synth\Bootstrap::set('SCRIPTLINE_LISTENER', $finalData["target"]);
            else
                \Synth\Bootstrap::set('SCRIPTLINE_LISTENER', $finalData["listener"]);
        }

        if (isset($finalData["lang"])) {
            // Sanitize language code - remove extra chars from LLM parsing artifacts
            \Synth\Bootstrap::set('LLM_LANG', preg_replace('/[^a-z\-]/i', '', strtolower(trim($finalData["lang"]))));
        }

        if (isset($finalData["mood"])) {
            $finalData["mood"] = extractFirstEmoteMood($finalData["mood"]);
            \Synth\Bootstrap::set('SCRIPTLINE_ANIMATION', GetAnimationHex($finalData["mood"]));
            \Synth\Bootstrap::set('SCRIPTLINE_EXPRESSION', GetExpression($finalData["mood"]));
        }

        // Store the entire response for TTS systems that need additional data like emotions
        \Synth\Bootstrap::set('LAST_LLM_RESPONSE', $finalData);
        return $mangledBuffer;
    }

    // Expose only the finished reply, without queueing a speculative command.
    public function pendingActionReply(): ?array
    {
        return $this->replyStream?->reply;
    }

    // Method to close the data processing operation
    /** The first finish reason the provider reported for this call ("stop", "length", ...), or null when it sent none. */
    public function privateFinishReason(): ?string
    {
        return is_string($this->_privateFinishReason) ? $this->_privateFinishReason : null;
    }

    public function close($callName='')
    {
        if (($this->primary_handler instanceof SynthProviderStream || is_resource($this->primary_handler))) {
            synth_provider_close($this->primary_handler);
        }
        $this->primary_handler = null;
        // Use callName just for logging purposes.
        if (empty($callName))
            $callName=$this->name;
        else
            $callName=$this->name."/".$callName;

        $json_response = $this->_lastStreamedObject;
        $usage = is_array($this->_streamUsage) && $this->_streamUsage !== []
            ? $this->_streamUsage
            : (is_array($json_response) && is_array($json_response["usage"] ?? null) && $json_response["usage"] !== []
                ? $json_response["usage"]
                : null);

        if (is_array($json_response) && trim((string) $this->_buffer) !== '') {
                if (\Synth\Bootstrap::db()) {
                    $auditRecord = array(
                        'request' => json_encode($this->_dataSent),
                        'result' => "Ok",
                        'connector'=>$callName,
                        'url'=>$this->_url
                    );
                    if ($usage !== null) {
                        $auditRecord['usage'] = json_encode($usage);
                    }
                    (new \Synth\Core\DbManager\Dao\ProviderAuditDao(\Synth\Bootstrap::db()))->record($auditRecord);
                }

        }
        else {
                if (\Synth\Bootstrap::db()) {
                    $auditRecord = array(
                        'request' => json_encode($this->_dataSent),
                        'result' => "ERROR|INVALID JSON RESPONSE",
                        'connector'=>$this->name,
                        'url'=>$this->_url
                    );
                    if ($usage !== null) {
                        $auditRecord['usage'] = json_encode($usage);
                    }
                    (new \Synth\Core\DbManager\Dao\ProviderAuditDao(\Synth\Bootstrap::db()))->record($auditRecord);
                }
        }
        $this->flushContextSentLog();
        // Write the buffer to the log file without timestamp separators
        file_put_contents(dirname(__DIR__, 3) . "/log/output_from_llm.log", \Synth\Drivers\Llm\Logging\PrivateReplyAudit::forFile((string)$this->_buffer) . "\n", FILE_APPEND);
        file_put_contents(dirname(__DIR__, 3) . "/log/output_from_llm.log","\n== ".date(DATE_ATOM)." END\n\n", FILE_APPEND);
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
        @file_put_contents(
            dirname(__DIR__, 3) . "/log/context_sent_to_llm.log",
            date(DATE_ATOM) . "\n=\n" . \Synth\Drivers\Llm\Logging\PrivateReplyAudit::forFile($encoded) . "\n=\n",
            FILE_APPEND
        );
    }

   

    // Method to close the data processing operation
    public function processActions()
    {
        $parsedResponse = $this->replyStream?->reply;
        if ($parsedResponse === null) return [];
        $alreadysent = &\Synth\Managers\DialogueManager\TurnState::current()->alreadySent;

        if ($this->_functionName) {
            Logger::info("Old function scheme");
            require_once(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . "managers/ActionsManager/Native/synth_command_payload.php");
            $parameterArr = json_decode($this->_parameterBuff, true);
            if (is_array($parameterArr)) {
                $parameter = $parameterArr;
                $functionCodeName = getFunctionCodeName($this->_functionName);
                $parameter = buildFunctionExecutionParameter($functionCodeName, $parameter);
                $commandStr = synthEncodeActionLine(\Synth\Bootstrap::config("SYNTH_NAME"), $functionCodeName, $parameterArr, $parameter) . "\n";

                if (!isset($alreadysent[md5($commandStr)])) {
                    $this->_commandBuffer[] = $commandStr;

                }

                $alreadysent[md5($commandStr)] = $commandStr;
                if (ob_get_level()) @ob_flush();
            } else 
                return null;
        } else {
            \Synth\Bootstrap::setAt('DEBUG_DATA', "RAW", $this->_buffer);
            \Synth\Bootstrap::forget('_JSON_BUFFER');
            if (empty($parsedResponse["action"])) return [];
            $parsedResponse["target"] ??= "";
            $executionContext = buildFunctionExecutionContextFromResponse($parsedResponse);
            Logger::info("openrouterjson: Prepared command payload for " . strval($executionContext["function_code_name"] ?? ""));
            queueFunctionExecutionCommand($this->_commandBuffer, $alreadysent, $executionContext, "openrouterjson");
            if (ob_get_level()) @ob_flush();
        }

        //print_r($parsedResponse);
        Logger::info("openrouterjson: Returning command buffer with " . count($this->_commandBuffer) . " commands");
        if (!empty($this->_commandBuffer)) {
            foreach ($this->_commandBuffer as $cmd) {
                Logger::info("openrouterjson: Buffer contains: {$cmd}");
            }
        }
        return $this->_commandBuffer;
    }

    public function isDone()
    {
        if ($this->_forcedClose)
            return true;
        return !$this->primary_handler || synth_provider_eof($this->primary_handler);
    }

    public function setDone()
    {
        $this->_forcedClose=true;
        
    }

    public function fast_request($contextData, $customParms,$callName='')
    {
        
        if ($callName === 'formatter') $this->resetReply();
        $stage = in_array($callName, ['standard', 'formatter'], true) ? $callName : null;
        $this->init_connector($customParms);

        require_once(dirname(__DIR__, 3) . "/managers/MessageHandler/Native/json_response.php");
        if (function_exists('synthEnsureNarratorJsonResponseState')) {
            synthEnsureNarratorJsonResponseState('OPENROUTERJSON_FAST');
        }
        
        if (empty($callName))
            $callName=$this->name;
        else
            $callName=$this->name."/".$callName;


        $MAX_TOKENS=((isset(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["max_tokens"]) ? \Synth\Bootstrap::config("CONNECTOR")[$this->name]["max_tokens"] : 48)+0);

        $temperature = floatval((\Synth\Bootstrap::config("CONNECTOR")[$this->name]["temperature"]) ? : 0.7);
        if ($temperature < 0.0) $temperature = 0.0;
        else if ($temperature > 2.0) $temperature = 2.0; 

        $presence_penalty = floatval((\Synth\Bootstrap::config("CONNECTOR")[$this->name]["presence_penalty"]) ? : 0.0);
        if ($presence_penalty < -2.0) $presence_penalty = -2.0;
        else if ($presence_penalty > 2.0) $presence_penalty = 2.0; 

        $frequency_penalty = floatval((\Synth\Bootstrap::config("CONNECTOR")[$this->name]["frequency_penalty"]) ? : 0.0); 
        if ($frequency_penalty < -2.0) $frequency_penalty = -2.0;
        else if ($frequency_penalty > 2.0) $frequency_penalty = 2.0; 

        $repetition_penalty = floatval((\Synth\Bootstrap::config("CONNECTOR")[$this->name]["repetition_penalty"]) ? : 0.0);
        if ($repetition_penalty < 0.0) $repetition_penalty = 0.0;
        else if ($repetition_penalty > 2.0) $repetition_penalty = 2.0; 

        $top_p = floatval((\Synth\Bootstrap::config("CONNECTOR")[$this->name]["top_p"]) ? : 1.0);
        if ($top_p > 1) $top_p = 1.0;
        else if ($top_p < 0.0) $top_p = 0.0; 

        $min_p = floatval((\Synth\Bootstrap::config("CONNECTOR")[$this->name]["min_p"]) ? : 0.0);
        if ($min_p > 1) $min_p = 1.0;
        else if ($min_p < 0.0) $min_p = 0.0; 

        $top_a = floatval((\Synth\Bootstrap::config("CONNECTOR")[$this->name]["top_a"]) ? : 0.0);
        if ($top_a > 1) $top_a = 1.0;
        else if ($top_a < 0.0) $top_a = 0.0; 

        $top_k = intval((\Synth\Bootstrap::config("CONNECTOR")[$this->name]["top_k"]) ? : 0);
        if ($top_k < 0) $top_k = 0; 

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
            'usage'=> ["include"=>true],
            'max_tokens' => $MAX_TOKENS,
            'temperature' => $temperature, 
            'top_k' => $top_k,
            'top_p' => $top_p, 
            'min_p' => $min_p,
            'top_a' => $top_a,
            'presence_penalty' => $presence_penalty, 
            'frequency_penalty' => $frequency_penalty, 
            'repetition_penalty' => $repetition_penalty,
            'stop'=>[
                    'USER',
                ],
            'transforms'=>[]
        );

        if (isset(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["stop"])&&sizeof(\Synth\Bootstrap::config("CONNECTOR")[$this->name]["stop"])>0) {
            $data["stop"]=\Synth\Bootstrap::config("CONNECTOR")[$this->name]["stop"];
        }
        // Override

       

        if (isset($customParms["MAX_TOKENS"])) {
            if ($customParms["MAX_TOKENS"]==0) {
                unset($data["max_tokens"]);
            } elseif ($customParms["MAX_TOKENS"]) {
                $data["max_tokens"]=$customParms["MAX_TOKENS"];
            }
        }

        if (\Synth\Bootstrap::has('FORCE_MAX_TOKENS')) {
            if (\Synth\Bootstrap::config("FORCE_MAX_TOKENS")==0) {
                unset($data["max_tokens"]);
            } else {
                $data["max_tokens"]=\Synth\Bootstrap::config("FORCE_MAX_TOKENS");

            }
        }
        

        // Mistral AI API does not support penalty params
        if ($this->_is_mistral_ai) {
            unset($data["presence_penalty"]); 
            unset($data["frequency_penalty"]);
        } 
        
        if ($this->_is_grok) { //Argument not supported on this model: stop
            unset($data["stop"]); 
        }  

        if ($this->_is_reasoning) { // add parameter to hide <think> content
            $data["reasoning"] = array ('exclude' => true,'enabled'=>false); // Use reasoning but don't include it in the response
            //$data["reasoning"] = array ('exclude' => true, 'effort' => 'low'); // reduce reasoning tokens - OpenAI
            //$data["reasoning"] = array ('exclude' => true, 'max_tokens' => 64 ); // reduce reasoning tokens - Anthropic 
            //Logger::debug("reasoning " . $this->_model);
            if (!(stripos($this->_model, "qwen3-") === false)) {//qwen3
                $data["enable_thinking"] = false;
            }       
            if (stripos($this->_model, "grok-3-mini") != false) {//grok-3-mini needs reasoning cand cannot be disabled
                $data["reasoning"]["enabled"] = true;
            }        
    }
        
        if ($this->_is_openai) {
            // OpenAI models use max_completion_tokens
            $data['max_completion_tokens'] = $MAX_TOKENS;
            unset($data['max_tokens']); 
            if ($this->_is_reasoning) {
                $data["reasoning"] = array ('exclude' => true, 'effort' => 'low'); // reduce reasoning tokens - OpenAI
            }
        }

        if ($this->_has_reasoning_metadata) {
            if ($this->_reasoning_config !== []) {
                $data["reasoning"] = $this->_reasoning_config;
            } else {
                unset($data["reasoning"]);
            }
            unset($data["enable_thinking"]);
        } elseif ($this->_reasoning_config !== []) {
            $data["reasoning"] = $this->_reasoning_config;
        }

        if ($MAX_TOKENS<1) {
            $data["max_tokens"]+=0;

            unset($data["max_completion_tokens"]); 
            unset($data["max_tokens"]); 

        }

        if (!empty(\Synth\Bootstrap::config('CONNECTOR')["openrouterjson"]["PROVIDER"])) {
            $providers=explode(",",\Synth\Bootstrap::config("CONNECTOR")["openrouterjson"]["PROVIDER"]);
            $data["provider"]=["order"=>$providers];
        } 

        if (isset($this->_fallback_models) && (is_array($this->_fallback_models)) && (count($this->_fallback_models) > 0)) {
            $data['models'] = $this->_fallback_models;
        }


        if (isset($this->_providers_sort) && (in_array($this->_providers_sort,['price','throughput','latency']))) {
            $data['provider']['sort'] = $this->_providers_sort; 
        }

        if (isset($this->_providers2ignore) && (is_array($this->_providers2ignore)) && (count($this->_providers2ignore) > 0)) {
            $data['provider']['ignore'] = $this->_providers2ignore; 
        }

        if (isset($this->_provider_quantizations) && (is_array($this->_provider_quantizations)) && (count($this->_provider_quantizations) > 0)) {
            $data['provider']['quantizations'] = $this->_provider_quantizations; 
        }

        if (isset($this->_provider_max_price) && (is_array($this->_provider_max_price)) && (count($this->_provider_max_price) == 2)) {
            $json_price = json_encode($this->_provider_max_price); 
            if (isset($json_price))
                $data['provider']['max_price'] = json_decode($json_price);
        }
        
        
        [$bounds, $maxResponseBytes, $omitPayloadLogs] = \Synth\Drivers\Llm\LlmWrapper::takeFastOptions($customParms);

        foreach ($customParms as $parm=>$value) {
            $data[$parm]=$value;
        }
        
        // Add Google safety settings if block_none is enabled in metadata (for Google models via OpenRouter)
        if (isset(\Synth\Bootstrap::config('CONNECTOR')[$this->name]["block_none"]) && \Synth\Bootstrap::config("CONNECTOR")[$this->name]["block_none"]) {
            // Only add safety settings if this is a Google/Gemini model
            if (preg_match('/google|gemini/i', $this->_model)) {
                $data["safety_settings"] = [
                    ["category" => "HARM_CATEGORY_HARASSMENT", "threshold" => "BLOCK_NONE"],
                    ["category" => "HARM_CATEGORY_HATE_SPEECH", "threshold" => "BLOCK_NONE"],
                    ["category" => "HARM_CATEGORY_SEXUALLY_EXPLICIT", "threshold" => "BLOCK_NONE"],
                    ["category" => "HARM_CATEGORY_DANGEROUS_CONTENT", "threshold" => "BLOCK_NONE"]
                ];
            }
        }
        
        $data["transforms"]=[];

        \Synth\Bootstrap::setAt('DEBUG_DATA', "full", ($data));
     
        
        $headers = array(
            'Content-Type: application/json',
            ("Authorization: Bearer " . \Synth\Bootstrap::config('CONNECTOR')[$this->name]["API_KEY"]),
            "HTTP-Referer:  https://dwemerdynamics.com/",
            "X-Title: Dwemer Dynamics"
        );

        $httpOptions = array(
            'follow_location' => 0,
            'method' => 'POST',
            'header' => implode("\r\n", $headers),
            'content' => json_encode($data),
            // Background calls need the same model allowance as streaming dialogue unless a caller specifies a tighter bound.
            'timeout' => max(intval(\Synth\Bootstrap::config("HTTP_TIMEOUT") ?? 30), $this->_timeout)
        );
        $options = array('http' => $bounds + $httpOptions);

        $context = stream_context_create($options);
        
        if (!$omitPayloadLogs) {
            file_put_contents(dirname(__DIR__, 3) . "/log/context_sent_to_llm_fast.log",date(DATE_ATOM)."\n=\n".\Synth\Drivers\Llm\Logging\PrivateReplyAudit::forFile(var_export($data,true))."\n=\n", FILE_APPEND);
        }

        try {
            if (PHP_SAPI === 'cli' && getenv('PHPUNIT_TEST') && \Synth\Bootstrap::has('mockConnectorSend')) {
                $mockResponse = call_user_func(\Synth\Bootstrap::config('mockConnectorSend'), $this->_url, $context);
                $json_response = is_resource($mockResponse)
                    ? stream_get_contents($mockResponse)
                    : $mockResponse;
                if (is_string($json_response) && strlen($json_response) > $maxResponseBytes) {
                    $json_response = false;
                }
            } else {
                $json_response = synth_provider_fetch($this->_url, $context, $responseHeaders, $maxResponseBytes, dialogue: $stage !== null);
            }
            if ($json_response === false) {
               $error = error_get_last();
              \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'OpenRouterJsonDriver', "Error fetching response from URL: " . $this->_url . ". Error: " . ($error['message'] ?? 'unknown'));
            }
        } catch (Exception $e) {
            if ($e instanceof \Synth\Drivers\Llm\ModelBusy || $e instanceof SYNTHProtocolCancelled
                || ($stage !== null && $e instanceof \DomainException && $e->getMessage() === 'provider_access_denied')) {
                throw $e;
            }
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'OpenRouterJsonDriver', "Exception occurred while fetching response from URL: " . $this->_url . ". Exception: " . $e->getMessage());
            $json_response = false;
        }

        if ($json_response) {
            $text_response = $stage === null ? json_decode($json_response, true)
                : \Synth\Drivers\Llm\Response\TwoStepReply::decode(
                    $json_response, $responseHeaders ?? [], $stage, 'delta', $this->primary_handler
                );
            if ($stage !== null && $text_response === null) return '';
            
            // Check for API error response (e.g., {"error": {"message": "..."}})
            if (is_array($text_response) && isset($text_response["error"])) {
                if (!$omitPayloadLogs) {
                    file_put_contents(
                        dirname(__DIR__, 3) . "/log/output_from_llm_fast.log",
                        date(DATE_ATOM)."\n=\n".$json_response."\n=\n",
                        FILE_APPEND
                    );
                }
                $errorMsg = "ERROR|API_ERROR";
                if (is_array($text_response["error"]) && isset($text_response["error"]["message"])) {
                    $errorMsg .= "|" . substr($text_response["error"]["message"], 0, 200);
                } else if (is_string($text_response["error"])) {
                    $errorMsg .= "|" . substr($text_response["error"], 0, 200);
                }
                \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'fast_request', "API error from '{$this->_url}': " . ($omitPayloadLogs ? "provider error" : json_encode($text_response["error"])));
                if (!$omitPayloadLogs && \Synth\Bootstrap::db()) {
                    $auditRecord = array(
                        'request' => json_encode($data),
                        'result' => $errorMsg,
                        'connector'=>$callName,
                        'url'=>$this->_url
                    );
                    if (isset($text_response["usage"]) && is_array($text_response["usage"]) && $text_response["usage"] !== []) {
                        $auditRecord['usage'] = json_encode($text_response["usage"]);
                    }
                    (new \Synth\Core\DbManager\Dao\ProviderAuditDao(\Synth\Bootstrap::db()))->record($auditRecord);
                }
                return "";
            }
           
            if (is_valid_array($text_response)) {
                if (!$omitPayloadLogs) {
                    file_put_contents(
                        dirname(__DIR__, 3) . "/log/output_from_llm_fast.log",
                        date(DATE_ATOM)."\n=\n".json_encode($text_response, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n=\n",
                        FILE_APPEND
                    );
                }
                if (!$omitPayloadLogs && \Synth\Bootstrap::db()) {
                    (new \Synth\Core\DbManager\Dao\ProviderAuditDao(\Synth\Bootstrap::db()))->record(
                        array(
                            'request' => json_encode($data),
                            'result' => "Ok",
                            'usage'=>json_encode($text_response["usage"] ?? []),
                            'connector'=>$callName,
                            'url'=>$this->_url
                        ));
                }
                return $text_response["choices"][0]["message"]["content"];    
            }
            else {
                if (!$omitPayloadLogs) {
                    file_put_contents(
                        dirname(__DIR__, 3) . "/log/output_from_llm_fast.log",
                        date(DATE_ATOM)."\n=\n".$json_response."\n=\n",
                        FILE_APPEND
                    );
                }
                if (!$omitPayloadLogs && \Synth\Bootstrap::db()) {
                    $auditRecord = array(
                        'request' => json_encode($data),
                        'result' => "ERROR|INVALID JSON RESPONSE|" . substr($json_response, 0, 200),
                        'connector'=>$callName,
                        'url'=>$this->_url
                    );
                    if (is_array($text_response) && isset($text_response["usage"]) && is_array($text_response["usage"]) && $text_response["usage"] !== []) {
                        $auditRecord['usage'] = json_encode($text_response["usage"]);
                    }
                    (new \Synth\Core\DbManager\Dao\ProviderAuditDao(\Synth\Bootstrap::db()))->record($auditRecord);
                }
                \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'fast_request', "Invalid JSON from '{$this->_url}': " . substr($json_response, 0, 500));
                return "";
                
            }
            
        } else {
            if (!$omitPayloadLogs) {
                file_put_contents(
                    dirname(__DIR__, 3) . "/log/output_from_llm_fast.log",
                    date(DATE_ATOM)."\n=\nNO RESPONSE\n=\n",
                    FILE_APPEND
                );
            }
            $lastError = error_get_last();
            $errorDetail = $lastError ? $lastError['message'] : 'unknown';
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'fast_request', "No response from '{$this->_url}': {$errorDetail}");
            if (!$omitPayloadLogs && \Synth\Bootstrap::db()) {
                (new \Synth\Core\DbManager\Dao\ProviderAuditDao(\Synth\Bootstrap::db()))->record(
                    array(
                        'request' => json_encode($data),
                        'result' => "ERROR|NO RESPONSE|" . substr($errorDetail, 0, 200),
                        'connector'=>$this->name,
                        'url'=>$this->_url
                    ));
            }
        }
            
    }

}
