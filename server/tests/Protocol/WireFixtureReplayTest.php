<?php declare(strict_types=1);
require_once dirname(__DIR__).'/Fixtures/DatabaseTestCase.php';
require_once dirname(__DIR__,2).'/api/v2/routes.php';

// Wire replay gate (R01). Every client->server v2 fixture in protocol/v2/fixtures/valid is posted over real HTTP to the
// real root endpoint that serves it (main.php, or itt.php for the visual capture), and the response is compared with a
// pinned golden in tests/Fixtures/wire_replay/. The run covers both main.php paths: the native api/v2 routes and the
// legacy api/v2/pipeline.php, so later rewrites of either are gated.
//
// Determinism: every fixture runs in its own session (its session_id gets a "replay-<hash of the fixture name>:" prefix), after an init with
// the fixture's own capabilities and, for a context-bound event, an acknowledged minimal context at the fixture's
// context_sequence. The LLM is a loopback provider with a fixed reply, TTS points at a closed port, outbound curl is
// disabled and the background processor never starts. Volatile values (ids minted per run, clocks, hashes) are masked
// by key before comparison; everything else, including every refusal, is pinned.
//
// Intentional changes: rerun with SYNTH_UPDATE_REPLAY_GOLDEN=1 and review the golden diff.
final class WireFixtureReplayTest extends DatabaseTestCase
{
    private const LLM_REPLY='{"character":"Codsworth","listener":"Player","message":"Replay reply R01.","mood":"default","action":"","target":""}';
    // Keys whose values are minted per run. Their presence and type stay pinned.
    private const VOLATILE=['server_version','utterance_id','cache_key','message_id','deadline_ms','created_at','updated_at',
        'expires_at','elapsed_ms','elapsed_total_ms','timestamp','ts','media_id','sha256','task_id','execution_id','state_id',
        'revision_id','next_cursor','notify_wake_port','rpc_game_token','token','duration_ms','age_ms','reset_epoch'];

    private array $servers=[];
    private $connection=null;
    private string $address='';
    private string $log='';
    private string $llmDir='';
    private string $profile='';

    private function startServer(string $router,array $environment): string {
        $listener=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);
        $this->assertIsResource($listener);$address=stream_socket_get_name($listener,false);fclose($listener);
        $pipes=[];
        $server=proc_open([PHP_BINARY,'-d','output_buffering=4096','-d','disable_functions=curl_exec,shell_exec,exec,system,passthru',
            '-S',$address,$router],[0=>['pipe','r'],1=>['file',$this->log,'a'],2=>['file',$this->log,'a']],$pipes,dirname(__DIR__,2),$environment);
        $this->assertIsResource($server);fclose($pipes[0]);$this->servers[]=$server;
        for($i=0;$i<200;++$i){$probe=@stream_socket_client('tcp://'.$address,$errno,$error,0.01);if($probe){fclose($probe);return $address;}usleep(10000);}
        $this->fail('Disposable HTTP fixture failed to start');
    }

    public function setUp(): void {
        parent::setUp();
        $this->connection=pg_connect(synthTestConnectionString(),PGSQL_CONNECT_FORCE_NEW);
        $this->assertNotFalse($this->connection);
        $this->log=tempnam(sys_get_temp_dir(),'synth-wire-replay-');
        $this->llmDir=sys_get_temp_dir().'/synth-wire-replay-llm-'.bin2hex(random_bytes(6));mkdir($this->llmDir,0700);
        file_put_contents($this->llmDir.'/reply',self::LLM_REPLY);
        $environment=synthTestDatabaseEnvironment(['SYNTH_DB_NAME'=>synthTestDatabaseName()]);unset($environment['PHPUNIT_TEST']);
        $environment['SYNTH_BACKGROUND_START_SCRIPT']='/nonexistent-disposable-background-script';
        $environment['SYNTH_BACKGROUND_PORT']='61999';
        $notifyRouter=$this->llmDir.'/notify_router.php';
        file_put_contents($notifyRouter,"<?php declare(strict_types=1);\n"
            ."\$path=strval(parse_url(\$_SERVER['REQUEST_URI']??'',PHP_URL_PATH));\n"
            ."if (\$path==='/rpc/session' || \$path==='/notify') { http_response_code(204); exit; }\n"
            ."header('Content-Type: application/json');\n"
            ."echo \$path==='/rpc/status' ? '{\"connected\":false,\"sessions\":[]}' : '{\"sessions\":[]}';\n");
        $notify=$this->startServer($notifyRouter,$environment);
        $environment['SYNTH_NOTIFY_PORT']='8091';
        $environment['SYNTH_NOTIFY_INTERNAL_PORT']=explode(':',$notify)[1];
        $llm=$this->startServer(dirname(__DIR__).'/Fixtures/loopback_llm_router.php',$environment+['SYNTH_LOOPBACK_LLM_DIR'=>$this->llmDir]);
        $this->seedConnectors('http://'.$llm.'/v1/chat/completions');
        $this->address=$this->startServer(dirname(__DIR__).'/Fixtures/wire_replay_router.php',$environment);
    }

    public function tearDown(): void {
        foreach ($this->servers as $server) if (is_resource($server)) {proc_terminate($server);proc_close($server);}
        $this->servers=[];
        if (is_resource($this->connection)||$this->connection instanceof PgSql\Connection) pg_close($this->connection);
        if ($this->log!=='' && file_exists($this->log)) unlink($this->log);
        if ($this->llmDir!=='' && is_dir($this->llmDir)) {
            foreach (glob($this->llmDir.'/*') ?: [] as $file) unlink($file);
            rmdir($this->llmDir);
        }
        parent::tearDown();
    }

    private function query(string $sql,array $params=[]): array {
        $result=pg_query_params($this->connection,$sql,$params);
        $this->assertNotFalse($result,pg_last_error($this->connection));
        return pg_fetch_all($result) ?: [];
    }

    // One loopback LLM, a TTS connector on a closed port, and the default NPC profile that uses them.
    private function seedConnectors(string $llmUrl): void {
        $llm=$this->query("INSERT INTO public.core_llm_connector(label,metadata,url,model,driver,reasoning_model,max_tokens,temperature,top_p)
            VALUES('wire replay llm','{}',$1,'loopback-model','openaijson',0,300,0.3,0.8) RETURNING id",[$llmUrl])[0]['id'];
        $tts=$this->query("INSERT INTO public.core_tts_connector(driver,label,metadata,url)
            VALUES('xtts-fastapi','wire replay tts','{}','http://127.0.0.1:9') RETURNING id")[0]['id'];
        // Every seeded connector, the narrator's included, goes to the stubs: the replay never leaves loopback.
        $this->query("UPDATE public.core_llm_connector SET url=$1,driver='openaijson',model='loopback-model'",[$llmUrl]);
        $this->query("UPDATE public.core_tts_connector SET driver='xtts-fastapi',url='http://127.0.0.1:9'");
        $this->assertSame([['n'=>'0']],$this->query("SELECT (SELECT count(*) FROM public.core_llm_connector WHERE url NOT LIKE 'http://127.0.0.1:%')
            +(SELECT count(*) FROM public.core_tts_connector WHERE url NOT LIKE 'http://127.0.0.1:%') AS n"),'a connector leaves loopback');
        $this->query("UPDATE public.core_profiles SET default_npc='0' WHERE default_npc='1'");
        $this->profile=strval($this->query("INSERT INTO public.core_profiles(label,default_npc,tts_connector_id,llm_primary_id,metadata)
            VALUES('wire replay default','1',$1,$2,'{}') RETURNING id",[$tts,$llm])[0]['id']);
    }

    private function post(string $path,array $event): array {
        $context=stream_context_create(['http'=>['method'=>'POST','ignore_errors'=>true,'timeout'=>30,
            'header'=>implode("\r\n",['Content-Type: application/json','Accept: application/x-ndjson']),
            'content'=>json_encode($event,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)]]);
        $body=@file_get_contents('http://'.$this->address.$path,false,$context);
        $status=0;$type='';
        foreach ($http_response_header ?? [] as $header) {
            if (preg_match('~^HTTP/\S+\s+(\d+)~',$header,$m)===1) $status=intval($m[1]);
            if (stripos($header,'Content-Type:')===0) $type=trim(explode(';',substr($header,13))[0]);
        }
        return [$status,$type,is_string($body) ? $body : ''];
    }

    // The fixture's session with its own capabilities and generation, then a minimal acknowledged context when the
    // event is bound to one. Returns what the priming answered, which is pinned beside the event's own response.
    private function prime(array $fixture): array {
        $primed=[];
        $base=array_intersect_key($fixture,array_flip(['schema','protocol_version','session_id','generation','game','runtime_variant',
            'client_version','runtime_version','capabilities']));
        if (($fixture['type'] ?? '')!=='init') {
            $init=$base+['type'=>'init','request_id'=>$fixture['session_id'].':init','turn_id'=>$fixture['session_id'].':init-turn',
                'payload'=>['locale'=>'en-US']+(($fixture['runtime_variant'] ?? '')==='vr' ? ['hmd_pose_fresh'=>false] : []),'context_sequence'=>0];
            $primed['init']=$this->summary(...$this->post('/main.php',$init));
        }
        $sequence=intval($fixture['context_sequence'] ?? 0);
        if ($sequence>0 && ($fixture['type'] ?? '')!=='context') {
            $payload=$fixture['payload'] ?? [];
            $actor=$payload['actor'] ?? $payload['character'] ?? $payload['performer'] ?? null;
            $playthrough=is_array($actor) ? strval($actor['playthrough_id'] ?? 'save-001') : 'save-001';
            $context=['playthrough_id'=>$playthrough,'snapshot_sequence'=>$sequence,
                'player'=>['form_id'=>'0x00000014','origin_plugin'=>'Fallout4.esm','playthrough_id'=>$playthrough,'display_name'=>'Player'],
                'audience'=>is_array($actor) && ($actor['form_id'] ?? '')!=='0x00000014' ? [$actor] : [],
                'active_quests'=>[],'nearby_items'=>[],'points_of_interest'=>[]];
            if (is_array($actor) && ($actor['form_id'] ?? '')!=='0x00000014') $context['target']=$actor;
            for ($i=1;$i<=$sequence;++$i) {
                $context['snapshot_sequence']=$i;
                $event=$base+['type'=>'context','request_id'=>$fixture['session_id'].':context-'.$i,
                    'turn_id'=>$fixture['session_id'].':context-turn-'.$i,'payload'=>$context,'context_sequence'=>0];
                $answer=$this->summary(...$this->post('/main.php',$event));
                if ($i===$sequence) $primed['context']=$answer;
            }
            if (is_array($actor) && ($actor['form_id'] ?? '')!=='0x00000014') $primed['npc']=$this->registerNpc(strval($fixture['game'] ?? 'fo4'),$actor);
            // A continuation answers a turn its client already owns. That parent turn needs the LLM, so the test
            // adopts the fixture's turn for its session directly, as the parent's admission would have done.
            $type=strval($fixture['type'] ?? '');
            if ($type==='action_result' || ($type==='trigger' && ($fixture['payload']['kind'] ?? '')==='rechat')) {
                $this->query('UPDATE public.core_runtime_session SET active_turn_id=$1,active_turn_sequence=$2
                    WHERE session_id=$3 AND active_generation=$4',[$fixture['turn_id'],$sequence,$fixture['session_id'],intval($fixture['generation'])]);
                $primed['adopted_turn']=true;
            }
        }
        return $primed;
    }

    // The context admission recorded the actor's identity; bind it to an NPC on the replay profile so that
    // profile-bound events reach the stubbed LLM and TTS instead of stopping at the missing NPC.
    private function registerNpc(string $game,array $actor): string {
        $identity=$this->query("SELECT id FROM public.core_actor_identity WHERE game=$1 AND upper(full_form_id)=upper($2) AND playthrough_id=$3",
            [$game,strval($actor['form_id'] ?? ''),strval($actor['playthrough_id'] ?? '')]);
        if (count($identity)!==1) return 'identity_missing';
        if ($this->query('SELECT 1 FROM public.core_npc WHERE actor_identity_id=$1',[$identity[0]['id']])!==[]) return 'registered';
        $name=strval($actor['display_name'] ?? 'Replay NPC');
        $this->query("INSERT INTO public.core_npc(npc_name,md5,actor_identity_id,scope_playthrough_id,profile_id,personality,voiceid)
            VALUES($1,md5($1),$2,$3,$4,'A calm settler.','replay_voice')",[$name,$identity[0]['id'],strval($actor['playthrough_id'] ?? ''),$this->profile]);
        return 'registered';
    }

    private function summary(int $status,string $type,string $body): array {
        return ['http_status'=>$status,'content_type'=>$type,'body'=>$this->normalizeBody($body)];
    }

    private function normalizeBody(string $body): mixed {
        $trimmed=trim($body);
        if ($trimmed==='') return '';
        $decoded=json_decode($trimmed,true);
        if (is_array($decoded)) return $this->mask($decoded);
        $lines=[];
        foreach (explode("\n",$trimmed) as $line) {
            $value=json_decode($line,true);
            $lines[]=is_array($value) ? $this->mask($value) : ['unparsed'=>$this->maskText($line)];
        }
        return $lines;
    }

    private function mask(mixed $value,string $key=''): mixed {
        if (in_array($key,self::VOLATILE,true)) return $value===null ? null : '<'.get_debug_type($value).'>';
        if (is_array($value)) {
            $out=[];
            foreach ($value as $k=>$v) $out[$k]=$this->mask($v,is_string($k) ? $k : $key);
            return $out;
        }
        return is_string($value) ? $this->maskText($value) : $value;
    }

    private function maskText(string $text): string {
        $text=preg_replace('~\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b~i','<uuid>',$text);
        $text=preg_replace('~\b[0-9a-f]{32,}\b~i','<hex>',$text);
        $text=preg_replace('~\b\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?~','<time>',$text);
        return strval($text);
    }

    private static function fixtures(): array {
        $dir=dirname(__DIR__,3).'/protocol/v2/fixtures/valid';
        $names=array_map('basename',glob($dir.'/*.json') ?: []);
        sort($names,SORT_STRING);
        return array_map(static fn($name)=>[$name,json_decode(file_get_contents($dir.'/'.$name),true,64,JSON_THROW_ON_ERROR)],$names);
    }

    public function testEveryClientFixtureReplaysToItsPinnedResponse(): void {
        $update=getenv('SYNTH_UPDATE_REPLAY_GOLDEN')==='1';
        $goldenDir=dirname(__DIR__).'/Fixtures/wire_replay';
        $failures=[];$routes=[];$types=[];$seen=[];
        foreach (self::fixtures() as [$name,$fixture]) {
            // Keyed by the fixture's name, not its position, so adding a fixture never rewrites the others' goldens.
            $prefix='replay-'.substr(sha1($name),0,8).':';
            $event=$fixture;$event['session_id']=$prefix.$fixture['session_id'];
            $visual=($fixture['schema'] ?? '')==='synth.visual_context.capture.v2';
            $type=$visual ? 'visual_context_capture' : strval($fixture['type']);
            $route=$visual ? 'itt.php' : (synth_api_v2_route($event) ?? 'api/v2/pipeline.php');
            $routes[$route]=($routes[$route] ?? 0)+1;$types[$type]=true;
            $primed=$this->prime($event);
            [$status,$contentType,$body]=$this->post($visual ? '/itt.php' : '/main.php',$event);
            $record=['fixture'=>$name,'type'=>$type,'route'=>$route,'primed'=>$primed,
                'response'=>['http_status'=>$status,'content_type'=>$contentType,'body'=>$this->normalizeBody($body)]];
            $text=json_encode($record,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";
            // The request's own ids are echoed back; name them by role so the golden does not depend on the prefix.
            $text=str_replace(json_encode($event['session_id'],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE),'"<session>"',$text);
            $golden=$goldenDir.'/'.$name;$seen[$name]=true;
            if ($status===0) $failures[]="$name: no HTTP answer";
            if ($update) {
                if (!is_dir($goldenDir)) mkdir($goldenDir,0777,true);
                file_put_contents($golden,$text);
                continue;
            }
            if (!is_file($golden)) {$failures[]="$name: no pinned response at tests/Fixtures/wire_replay/$name";continue;}
            if (file_get_contents($golden)!==$text) $failures[]="$name: response changed\n".$this->diff(file_get_contents($golden),$text);
        }
        foreach (glob($goldenDir.'/*.json') ?: [] as $golden) {
            if (!isset($seen[basename($golden)])) {
                if ($update) unlink($golden); else $failures[]=basename($golden).': pinned response has no fixture';
            }
        }
        // Both main.php paths and every native route are exercised.
        foreach (['speech_receipt','location_catalog','save_created','save_rollback','narrator','note','npc_hypnosis','npc_add','place_name','conversation','runtime_actor','api/v2/pipeline.php','itt.php'] as $route)
            if (($routes[$route] ?? 0)===0) $failures[]="route $route was not exercised";
        fwrite(STDERR,"wire replay: ".count($seen)." fixtures, ".count($types)." message types, routes ".json_encode($routes)
            .", stub LLM requests ".count(@file($this->llmDir.'/requests.ndjson',FILE_SKIP_EMPTY_LINES) ?: [])."\n");
        $this->assertSame([],$failures,implode("\n",$failures)."\n".substr(is_file($this->log) ? strval(file_get_contents($this->log)) : '',-3000));
    }

    private function diff(string $expected,string $actual): string {
        $a=explode("\n",$expected);$b=explode("\n",$actual);
        for ($i=0;$i<max(count($a),count($b));++$i) {
            if (($a[$i] ?? null)!==($b[$i] ?? null)) return "  line ".($i+1).":\n  pinned: ".($a[$i] ?? '<none>')."\n  now:    ".($b[$i] ?? '<none>');
        }
        return '';
    }
}
