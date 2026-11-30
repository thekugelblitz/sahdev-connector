<?php
// Isolated SQLite fixture: no WHMCS installation or production connection.
namespace WHMCS\Database {
    class Capsule {
        public static $db;
        public static function table($name){return new Query($name);}
        public static function schema(){return new class {public function hasTable($name){return true;}};}
        public static function connection(){return new class {public function transaction($fn){Capsule::$db->beginTransaction();try{$r=$fn();Capsule::$db->commit();return $r;}catch(\Throwable $e){Capsule::$db->rollBack();throw $e;}}};}
    }
    class Rows implements \IteratorAggregate {
        private $rows;public function __construct($r){$this->rows=$r;}public function all(){return $this->rows;}public function getIterator():\Traversable{return new \ArrayIterator($this->rows);}
    }
    class Query {
        private $name,$w=[],$b=[],$sort=[],$n=1000;
        public function __construct($n){$this->name=$n;}
        public function where($k,$op,$v=null){if(func_num_args()===2){$v=$op;$op='=';}$this->w[]="$k $op ?";$this->b[]=$v;return $this;}
        public function whereIn($k,$v){$this->w[]=$k.' IN ('.implode(',',array_fill(0,count($v),'?')).')';$this->b=array_merge($this->b,$v);return $this;}
        public function orderBy($k,$d='asc'){$this->sort[]="$k $d";return $this;}
        public function limit($n){$this->n=$n;return $this;}
        private function suffix(){return $this->w?' WHERE '.implode(' AND ',$this->w):'';}
        private function run($s,$b){$q=Capsule::$db->prepare($s);$q->execute($b);return $q;}
        public function get($cols=['*']){return new Rows($this->run('SELECT '.implode(',',$cols).' FROM '.$this->name.$this->suffix().($this->sort?' ORDER BY '.implode(',',$this->sort):'').' LIMIT '.$this->n,$this->b)->fetchAll(\PDO::FETCH_OBJ));}
        public function first($cols=['*']){$this->n=1;$rows=$this->get($cols)->all();return $rows[0]??null;}
        public function exists(){return $this->first()!==null;}
        public function pluck($col){return new Rows(array_map(function($r)use($col){return $r->$col;},$this->get([$col])->all()));}
        public function insertOrIgnore($data){$this->run('INSERT OR IGNORE INTO '.$this->name.' ('.implode(',',array_keys($data)).') VALUES ('.implode(',',array_fill(0,count($data),'?')).')',array_values($data));}
        public function insert($data){$this->run('INSERT INTO '.$this->name.' ('.implode(',',array_keys($data)).') VALUES ('.implode(',',array_fill(0,count($data),'?')).')',array_values($data));}
        public function update($data){return $this->run('UPDATE '.$this->name.' SET '.implode(',',array_map(function($k){return $k.'=?';},array_keys($data))).$this->suffix(),array_merge(array_values($data),$this->b))->rowCount();}
        public function delete(){return $this->run('DELETE FROM '.$this->name.$this->suffix(),$this->b)->rowCount();}
    }
}
namespace Sahdev\Lib {
    class PermissionService {const PERM_SETTINGS_MANAGE='settings';public static $allowed=true;public static function resolveCurrentAdminId(){return 1;}public static function hasPermission($a,$p){return self::$allowed;}}
}
namespace {
    require dirname(__DIR__).'/autoload.php';
    use WHMCS\Database\Capsule as DB;
    use Sahdev\Lib\CaseTimeline as Timeline;
    function check_token($context){if(($_POST['token']??'')!=='fixture')throw new RuntimeException('CSRF');}
    function generate_token($type){return '<input name="token" value="fixture">';}
    function expectCase($ok,$message){if(!$ok)throw new RuntimeException($message);}
    if(!defined('WHMCS'))define('WHMCS',true);
    function decrypt($value){return 'fixture-secret';}
    DB::$db=new PDO('sqlite::memory:');DB::$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    foreach([
        'tblsahdevcli_case_profiles (id INTEGER PRIMARY KEY AUTOINCREMENT,name TEXT,active INTEGER,policy TEXT)',
        'tblsahdevcli_case_snapshots (id INTEGER PRIMARY KEY AUTOINCREMENT,ticket_id INTEGER,source TEXT,event_key TEXT UNIQUE,payload TEXT,observed_at TEXT)',
        'tbltickets (id INTEGER,tid TEXT,title TEXT,userid INTEGER,date TEXT,status TEXT,urgency TEXT,service TEXT,message TEXT)',
        'tblticketlog (id INTEGER,date TEXT,tid INTEGER,action TEXT)',
        'tblsahdevcli_server_telemetry (id INTEGER PRIMARY KEY AUTOINCREMENT,server_id INTEGER,server_load TEXT,is_reachable INTEGER,reachability_error TEXT,server_stats_json TEXT,accounts_data_json TEXT,last_polled_at TEXT)',
        'tblsahdevcli_incidents (id INTEGER PRIMARY KEY AUTOINCREMENT,incident_num TEXT,title TEXT,severity TEXT,status TEXT,ticket_ids_json TEXT,detected_at TEXT)',
        'tblticketreplies (id INTEGER,tid INTEGER,date TEXT,admin TEXT,message TEXT)',
        'tblhosting (id INTEGER,userid INTEGER,domain TEXT,domainstatus TEXT,server INTEGER,dedicatedip TEXT,password TEXT)',
        'tblservers (id INTEGER,name TEXT,hostname TEXT,ipaddress TEXT,nameserver1 TEXT,nameserver2 TEXT,nameserver3 TEXT,nameserver4 TEXT,password TEXT)',
        'tbldomains (id INTEGER,userid INTEGER,domain TEXT,status TEXT,expirydate TEXT)',
    ] as $sql)DB::$db->exec('CREATE TABLE '.$sql);
    $policy=Timeline::validate(['enabled'=>1,'services'=>1,'servers'=>1,'domains'=>1,'tools'=>1,'messages'=>1,'ai'=>1]);
    DB::table('tblsahdevcli_case_profiles')->insert(['name'=>'Test','active'=>1,'policy'=>json_encode($policy)]);
    $at=date('Y-m-d H:i:s',time()-3600);
    DB::table('tbltickets')->insert(['id'=>1,'userid'=>7,'date'=>$at,'status'=>'Open','urgency'=>'High','service'=>'S10','message'=>'Site is down. password=hidden']);
    DB::table('tblticketreplies')->insert(['id'=>2,'tid'=>1,'date'=>$at,'admin'=>'','message'=>'Still down']);
    DB::table('tblhosting')->insert(['id'=>10,'userid'=>7,'domain'=>'example.test','domainstatus'=>'Active','server'=>3,'dedicatedip'=>'192.0.2.1','password'=>'must-not-leak']);
    DB::table('tblservers')->insert(['id'=>3,'name'=>'Server','hostname'=>'srv.example.test','ipaddress'=>'192.0.2.1','nameserver1'=>'ns.example.test','password'=>'server-secret']);
    Timeline::capture(1,'diagnostics','run1',['status'=>'observed','summary'=>'A: 192.0.2.1','observed_at'=>$at]);
    Timeline::capture(1,'diagnostics','run1',['status'=>'observed','summary'=>'Changed']);
    $data=Timeline::read(1);$snap=DB::table('tblsahdevcli_case_snapshots')->first();
    expectCase($snap->observed_at===$at&&count(DB::table('tblsahdevcli_case_snapshots')->get()->all())===1,'Deduplication/timestamps');
    expectCase($data['context']['server']['hostname']==='srv.example.test','Allowlisted server data');
    expectCase(strpos(json_encode($data),'must-not-leak')===false&&strpos(json_encode($data),'server-secret')===false&&strpos(json_encode($data),'password=hidden')===false,'Secret exclusions');
    // Broader context: optional sources, display decoration and per-source AI opt-ins.
    $strip=function($s){return preg_replace('/"read_at":"[^"]*"/','',$s);};
    $baseline=$strip(Timeline::promptBlock(1));
    DB::table('tblticketlog')->insert(['id'=>1,'date'=>$at,'tid'=>1,'action'=>'Status changed to In Progress (by Admin User)']);
    DB::table('tblticketlog')->insert(['id'=>2,'date'=>$at,'tid'=>1,'action'=>'Ticket note added: root password is hunter2 status']);
    DB::table('tblticketlog')->insert(['id'=>3,'date'=>$at,'tid'=>1,'action'=>'New Ticket Response made by User']);
    DB::table('tblticketlog')->insert(['id'=>4,'date'=>$at,'tid'=>2,'action'=>'Status changed to Closed']);
    DB::table('tblsahdevcli_server_telemetry')->insert(['server_id'=>3,'server_load'=>'4.20','is_reachable'=>0,'reachability_error'=>'timeout token=abc999','server_stats_json'=>json_encode(['flagged_service_outages'=>['httpd down']]),'accounts_data_json'=>json_encode(['acct-secret-list']),'last_polled_at'=>date('Y-m-d H:i:s',time()-7200)]);
    DB::table('tblsahdevcli_incidents')->insert(['incident_num'=>'INC-7','title'=>'Surge on Server','severity'=>'Critical','status'=>'Active','ticket_ids_json'=>'[1,4]','detected_at'=>$at]);
    DB::table('tblsahdevcli_incidents')->insert(['incident_num'=>'INC-8','title'=>'Unrelated','severity'=>'High','status'=>'Active','ticket_ids_json'=>'[11]','detected_at'=>$at]);
    DB::table('tbltickets')->insert(['id'=>4,'tid'=>'XYZ-4','title'=>'Email bounce','userid'=>7,'date'=>$at,'status'=>'Open','urgency'=>'Low','service'=>'','message'=>'related-body-must-not-show']);
    DB::table('tbltickets')->insert(['id'=>5,'tid'=>'XYZ-5','title'=>'Closed one','userid'=>7,'date'=>$at,'status'=>'Closed','urgency'=>'Low','service'=>'','message'=>'x']);
    DB::table('tbltickets')->insert(['id'=>6,'tid'=>'XYZ-6','title'=>'Other client','userid'=>8,'date'=>$at,'status'=>'Open','urgency'=>'Low','service'=>'','message'=>'x']);
    expectCase($strip(Timeline::promptBlock(1))===$baseline,'New sources off by default: AI block unchanged');
    expectCase(!isset(Timeline::view(1)['context']['server_health'])&&!array_filter(Timeline::read(1)['events'],function($e){return in_array($e['kind'],['status','incident'],true);}),'New sources off by default: display unchanged');
    $setPolicy=function($extra)use($policy){DB::table('tblsahdevcli_case_profiles')->where('active',1)->update(['policy'=>json_encode(array_merge($policy,$extra))]);};
    $setPolicy(['status_log'=>1,'telemetry'=>1,'incidents'=>1,'related'=>1]);
    $view=Timeline::view(1);$json=json_encode($view);
    $status=array_values(array_filter($view['events'],function($e){return $e['kind']==='status';}));
    expectCase(count($status)===1&&$status[0]['title']==='Status change'&&$status[0]['badge']['tone']==='info','Only workflow log lines become status events');
    expectCase(strpos($json,'hunter2')===false&&strpos($json,'New Ticket Response')===false,'Ticket log notes and non-status lines excluded');
    expectCase($view['context']['server_health']['reachable']===false&&strpos($json,'acct-secret-list')===false&&strpos($json,'abc999')===false,'Server health without account lists or secrets');
    expectCase(count($view['context']['incidents'])===1&&$view['context']['incidents'][0]['number']==='INC-7','Only incidents containing this ticket');
    expectCase(count($view['context']['related_tickets'])===1&&$view['context']['related_tickets'][0]['ticket']==='XYZ-4'&&strpos($json,'related-body-must-not-show')===false,'Related open tickets: same client, metadata only');
    $state=[];foreach($view['state'] as $s)$state[$s['key']]=$s;
    expectCase($state['server_health']['tone']==='bad'&&!empty($state['server_health']['stale']),'Unreachable, stale server health flagged');
    expectCase($state['incident']['tone']==='bad'&&$state['service']['tone']==='ok'&&$state['ticket']['value']==='Open · High','State tones');
    expectCase(isset($state['check'])&&$state['check']['tone']==='ok','Latest check in current state');
    $block=Timeline::promptBlock(1);
    expectCase(strpos($block,'In Progress')===false&&strpos($block,'server_health')===false&&strpos($block,'INC-7')===false&&strpos($block,'XYZ-4')===false&&strpos($block,'"badge"')===false&&strpos($block,'"state"')===false,'Staff-only sources stay out of AI context');
    $setPolicy(['status_log'=>1,'telemetry'=>1,'incidents'=>1,'related'=>1,'ai_status_log'=>1,'ai_telemetry'=>1,'ai_incidents'=>1,'ai_related'=>1]);
    $block=Timeline::promptBlock(1);
    expectCase(strpos($block,'In Progress')!==false&&strpos($block,'server_health')!==false&&strpos($block,'INC-7')!==false&&strpos($block,'XYZ-4')!==false&&is_array(json_decode($block,true)),'Per-source AI opt-in');
    $setPolicy(['status_log'=>1,'ai_status_log'=>1,'ai'=>0]);
    expectCase(Timeline::promptBlock(1)==='','Master AI opt-in still required');
    $setPolicy([]);
    expectCase(Sahdev\Lib\CaseTimelineInterpreter::toolTitle('dns lookup · Diagnostic observation')==='DNS lookup'&&Sahdev\Lib\CaseTimelineInterpreter::toolTitle('Check unavailable')==='Diagnostic check','Readable tool titles');
    $soon=Sahdev\Lib\CaseTimelineInterpreter::state(['domain'=>['domain'=>'a.test','status'=>'Active','expirydate'=>date('Y-m-d',time()+5*86400)]],[]);
    $gone=Sahdev\Lib\CaseTimelineInterpreter::state(['domain'=>['domain'=>'a.test','status'=>'Active','expirydate'=>date('Y-m-d',time()-86400)]],[]);
    expectCase($soon[0]['tone']==='warn'&&$gone[0]['tone']==='bad','Domain expiry tones');
    expectCase(Sahdev\Lib\CaseTimelineInterpreter::badge('tool','failed')['tone']==='bad'&&Sahdev\Lib\CaseTimelineInterpreter::badge('client','reported')['label']==='Client report','Badges');
    expectCase(Timeline::validate([])['related_days']===30&&Timeline::validate(['related_days'=>500])['related_days']===90&&Timeline::validate([])['ai_related']===false,'New policy keys default safely');
    DB::table('tblhosting')->where('id',10)->update(['userid'=>999]);
    expectCase(!isset(Timeline::read(1)['context']['hosting']),'Cross-client service rejected');
    expectCase(strpos(Timeline::promptBlock(1,false),'A: 192.0.2.1')===false,'Per-generation tool opt-out');
    DB::table('tbldomains')->insert(['id'=>55,'userid'=>7,'domain'=>'domain-only.test','status'=>'Active','expirydate'=>'2027-01-01']);
    DB::table('tbltickets')->where('id',1)->update(['service'=>'D55']);
    expectCase(Timeline::read(1)['context']['domain']['domain']==='domain-only.test','Domain-only ticket context');
    DB::table('tbltickets')->where('id',1)->update(['service'=>'S10']);
    DB::table('tblhosting')->where('id',10)->update(['userid'=>7]);
    DB::$db->exec('DROP TABLE tblservers');
    expectCase(count(array_filter(Timeline::read(1)['events'],function($e){return $e['kind']==='tool';}))===1,'Account failure must preserve tool evidence');
    Timeline::capture(1,'diagnostics','old',['summary'=>'Expired','observed_at'=>date('Y-m-d H:i:s',time()-100*86400)]);
    expectCase(count(DB::table('tblsahdevcli_case_snapshots')->get()->all())===1,'Expired data not reimported');
    DB::table('tblsahdevcli_case_snapshots')->insert(['ticket_id'=>1,'source'=>'fixture','event_key'=>'expired','payload'=>'{}','observed_at'=>date('Y-m-d H:i:s',time()-100*86400)]);
    expectCase(Timeline::prune(14)===1,'Explicit cleanup removes only expired snapshots');
    for($i=0;$i<25;$i++)Timeline::capture(1,'diagnostics','budget'.$i,['summary'=>str_repeat('x',1500)]);
    $block=Timeline::promptBlock(1);expectCase(strlen($block)<=12000&&is_array(json_decode($block,true)),'Bounded complete JSON');
    $secret=Timeline::clean('password="two words" Authorization: Bearer abc123 https://user:pass@host/');
    expectCase(strpos($secret,'two words')===false&&strpos($secret,'abc123')===false&&strpos($secret,'user:pass')===false,'Credential redaction');
    expectCase(Timeline::validate(['enabled'=>'false','limit'=>999,'days'=>0])['enabled']===false,'Boolean false respected');
    expectCase(Timeline::validate(['limit'=>999,'days'=>0])['limit']===100,'Limits clamped');
    $report=Sahdev\Lib\CaseTimelineInterpreter::message("Hi Ashish,\n\nThank you for your patience while we review your request. We are revalidating all commission entries. If you choose credit balance instead of withdrawal, we offer a 30% bonus. Please let us know if you prefer credit or standard withdrawal.\n\n---\nBest Regards!\nSupport Engineer\nOur ChatGPT Support Assistant: https://example.test",true);
    expectCase($report['title']==='Options & next steps','Decision event classification');
    expectCase(strpos($report['summary'],'30% bonus')!==false&&strpos($report['summary'],'prefer credit')!==false,'Offer and next decision retained');
    expectCase(strpos(json_encode($report),'Support Engineer')===false&&strpos(json_encode($report),'ChatGPT Support')===false,'Signature and promotional footer removed');
    $negative=Sahdev\Lib\CaseTimelineInterpreter::message('We have not escalated the issue yet. Please provide the error first.',true);
    expectCase(strpos($negative['summary'],'not escalated')!==false,'Negation survives extraction');
    $tool=Sahdev\Lib\CaseTimelineInterpreter::tool(json_encode(['tool'=>'toolsapi_dns_lookup','target'=>'example.test','facts'=>['records'=>[['value'=>'192.0.2.8']]]]),'observed');
    expectCase(strpos($tool['summary'],'192.0.2.8')!==false&&strpos($tool['summary'],'{')===false,'Structured evidence becomes readable facts');
    $largeTool=Sahdev\Lib\CaseTimelineInterpreter::tool(json_encode(['facts'=>array_fill(0,20,str_repeat('測',1500))]),'observed');
    expectCase(strlen(json_encode($largeTool))<32000,'Presentation stays within snapshot storage budget for multibyte evidence');
    foreach(Timeline::layouts() as $id=>$name)expectCase(Sahdev\Lib\AdminPreferences::normalizeArray(['ui_theme'=>$id])['ui_theme']===$id,'Layout preference persisted');
    $_GET=[];$_SERVER['REQUEST_METHOD']='POST';$_POST=['token'=>'fixture','save_profile'=>1,'name'=>'New','active'=>1,'enabled'=>1,'tools'=>1,'status_log'=>1,'ai_status_log'=>1,'related_days'=>7];
    $page=Sahdev\Lib\CaseTimelineSettings::render();expectCase(DB::table('tblsahdevcli_case_profiles')->where('active',1)->first()->name==='New','Create and activate policy');
    expectCase(Timeline::policy()['ai_status_log']&&Timeline::policy()['related_days']===7&&!Timeline::policy()['ai_telemetry']&&strpos($page,'name="ai_telemetry"')!==false,'Per-source settings saved and rendered');
    $_POST=['token'=>'fixture','save_profile'=>1,'profile_id'=>2,'name'=>'Updated','active'=>1,'enabled'=>1];Sahdev\Lib\CaseTimelineSettings::render();
    expectCase(!Timeline::policy()['tools'],'Source disable saved');
    $_POST=['token'=>'bad','delete_profile'=>1,'profile_id'=>2];try{Sahdev\Lib\CaseTimelineSettings::render();throw new RuntimeException('CSRF not checked');}catch(RuntimeException $e){expectCase($e->getMessage()==='CSRF','CSRF enforcement');}
    $_POST=['token'=>'fixture','delete_profile'=>1,'profile_id'=>2];Sahdev\Lib\CaseTimelineSettings::render();expectCase(!Timeline::policy()['enabled'],'Deleting active profile fails closed');
    $before=count(DB::table('tblsahdevcli_case_snapshots')->get()->all());Timeline::capture(1,'diagnostics','disabled',[]);expectCase($before===count(DB::table('tblsahdevcli_case_snapshots')->get()->all()),'Disabled collection writes nothing');
    Sahdev\Lib\PermissionService::$allowed=false;expectCase(strpos(Sahdev\Lib\CaseTimelineSettings::render(),'permission required')!==false,'Settings authorization');

    // v6 Cloud mode: interpretation runs on Sahdev Cloud (parity is proven by test_cloud_connector_e2e.php).
    // Offline here: what is sent, and that an unreachable Cloud leaves a working plain timeline.
    DB::table('tblsahdevcli_case_profiles')->insert(['name'=>'Cloud','active'=>1,'policy'=>json_encode($policy)]);
    DB::$db->exec('CREATE TABLE tblsahdevcli_settings (id INTEGER,processing_mode TEXT,cloud_base_url TEXT,cloud_key_id TEXT,cloud_key_secret_encrypted TEXT,cloud_instance_id TEXT,cloud_last_heartbeat TEXT,cloud_relay_hosts TEXT,compliance_mode INTEGER,pii_scrub_enabled INTEGER)');
    DB::table('tblsahdevcli_settings')->insert(['id'=>1,'processing_mode'=>'cloud','cloud_base_url'=>'http://127.0.0.1:9','cloud_key_id'=>'sk_test','cloud_key_secret_encrypted'=>'enc','cloud_instance_id'=>'whmcs-test','cloud_last_heartbeat'=>date('Y-m-d H:i:s'),'cloud_relay_hosts'=>'','compliance_mode'=>0,'pii_scrub_enabled'=>0]);
    $priv=function($name){$m=new ReflectionMethod(Timeline::class,$name);$m->setAccessible(true);return function(...$a)use($m){return $m->invoke(null,...$a);};};
    $plain=(object)['compliance_mode'=>0];$strict=(object)['compliance_mode'=>1];
    $sent=$priv('outbound')('password=hidden Bearer abc123 mail ann@example.test',$plain);
    expectCase(strpos($sent,'hidden')===false&&strpos($sent,'abc123')===false&&strpos($sent,'ann@example.test')!==false,'Cloud mode always redacts secrets before sending');
    expectCase(strpos($priv('outbound')('mail ann@example.test',$strict),'[REDACTED_EMAIL]')!==false,'Compliance mode scrubs PII before sending');
    $marker=$priv('messageEvent')(str_repeat('a',13000),true,false,[null,$plain]);
    expectCase(array_keys($marker)===['__interpret']&&$marker['__interpret']['type']==='message'&&$marker['__interpret']['staff']===true&&mb_strlen($marker['__interpret']['text'])===12000,'Message marker carries the plain text of the 12000 characters v5 interprets');
    $cloudView=Timeline::view(1);
    $leftover=array_filter($cloudView['events'],function($e){return isset($e['__interpret'])||isset($e['excerpt']);});
    expectCase(strpos($cloudView['notice'],'Sahdev Cloud is unreachable')!==false&&$cloudView['state']===[]&&!$leftover&&$cloudView['events'][0]['title']==='Request opened','Unreachable Cloud: plain v5 labels and a notice, no markers');
    $failed=new ReflectionProperty(Timeline::class,'cloudFailed');$failed->setAccessible(true);
    expectCase($failed->getValue()===true,'One failed Cloud call stops further calls in this request');
    Timeline::capture(1,'diagnostics','cloud-down',['status'=>'observed','summary'=>json_encode(['tool'=>'dns_lookup','facts'=>['a'=>'192.0.2.9']])]);
    $stored=json_decode(DB::table('tblsahdevcli_case_snapshots')->orderBy('id','desc')->first()->payload,true);
    expectCase(array_key_exists('presentation',$stored)&&$stored['presentation']===null,'Cloud-mode capture with Cloud down stores no presentation');
    $plainRead=Timeline::read(1);expectCase(!array_filter($plainRead['events'],function($e){return isset($e['__interpret']);}),'read() never leaks markers');
    echo "PASS: snapshot deduplication, timestamps, tenant scope, opt-outs, failure isolation, retention, JSON budget, redaction, broader-context sources and per-source AI opt-ins, current state and badges, nine preferences, policy CRUD, CSRF and permissions, Cloud-mode redaction, markers and unreachable-Cloud fallback.\n";
}
