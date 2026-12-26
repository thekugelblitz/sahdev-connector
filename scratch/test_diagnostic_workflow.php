<?php
// Offline integration harness: real SQLite queries for tenant filters and evidence persistence.
namespace WHMCS\Database {
    class Capsule {
        public static $db;
        public static $denyLock = false;
        public static function table($name) { return new Query($name); }
        public static function schema() { return new class { public function hasTable($name) { return (bool) Capsule::$db->query("SELECT name FROM sqlite_master WHERE type='table' AND name=" . Capsule::$db->quote($name))->fetchColumn(); } }; }
        public static function connection() { return new class { public function selectOne($sql, $args) { return (object) ['acquired'=>Capsule::$denyLock ? 0 : 1,'released'=>1]; } }; }
    }
    class Rows extends \ArrayIterator { public function toArray() { return $this->getArrayCopy(); } }
    class Query {
        private $table; private $filters=[]; private $params=[]; private $joins=''; private $limit=1000; private $order='';
        public function __construct($name) { $this->table=$name; }
        public function where($column,$operator,$value=null) { if (func_num_args()===2) { $value=$operator; $operator='='; } $this->filters[]="$column $operator ?"; $this->params[]=$value; return $this; }
        public function whereIn($column,$values) { $this->filters[]=$column.' IN ('.implode(',',array_fill(0,count($values),'?')).')'; $this->params=array_merge($this->params,$values); return $this; }
        public function leftJoin($table,$a,$op,$b) { $this->joins.=" LEFT JOIN $table ON $a $op $b"; return $this; }
        public function limit($n) { $this->limit=$n; return $this; }
        public function orderBy($column,$direction='asc') { $this->order=" ORDER BY $column $direction"; return $this; }
        private function clause() { return $this->filters ? ' WHERE '.implode(' AND ',$this->filters) : ''; }
        public function get($fields=['*']) { $q=Capsule::$db->prepare('SELECT '.implode(',',$fields).' FROM '.$this->table.$this->joins.$this->clause().$this->order.' LIMIT '.$this->limit); $q->execute($this->params); return new Rows($q->fetchAll(\PDO::FETCH_OBJ)); }
        public function first($fields=['*']) { return $this->limit(1)->get($fields)->getArrayCopy()[0] ?? null; }
        public function value($field) { $row=$this->first([$field]); return $row->$field ?? null; }
        public function exists() { return $this->first() !== null; }
        public function insert($values) { $q=Capsule::$db->prepare('INSERT INTO '.$this->table.' ('.implode(',',array_keys($values)).') VALUES ('.implode(',',array_fill(0,count($values),'?')).')'); $q->execute(array_values($values)); }
        public function update($values) { $q=Capsule::$db->prepare('UPDATE '.$this->table.' SET '.implode(',',array_map(static function($f){return $f.'=?';},array_keys($values))).$this->clause()); $q->execute(array_merge(array_values($values),$this->params)); }
        public function pluck($field) { return new Rows(array_map(static function($r)use($field){return $r->$field;},$this->get([$field])->getArrayCopy())); }
        public function updateOrInsert($keys,$values) { $data=array_merge($keys,$values); $fields=array_keys($data); $sql='INSERT INTO '.$this->table.' ('.implode(',',$fields).') VALUES ('.implode(',',array_fill(0,count($fields),'?')).') ON CONFLICT('.implode(',',array_keys($keys)).') DO UPDATE SET '.implode(',',array_map(static function($f){return $f.'=excluded.'.$f;},array_keys($values))); $q=Capsule::$db->prepare($sql); $q->execute(array_values($data)); }
        public function delete() { $q=Capsule::$db->prepare('DELETE FROM '.$this->table.$this->clause()); $q->execute($this->params); return $q->rowCount(); }
    }
}
namespace SahdevCloud\Lib {
    class ModuleLogger { public static function info(...$args) {} public static function warning(...$args) {} }
}
namespace SahdevCloud\Lib\Cloud {
    // $fake: null = this install is not connected, so the local flow runs.
    class CloudProvider {
        const NOT_CONNECTED = 'not connected'; public static $fake = null;
        public static function current() { return self::$fake; }
        public static function required(array $s) { throw new \RuntimeException(self::NOT_CONNECTED); }
    }
}
namespace {
    if (!defined('WHMCS')) define('WHMCS', true);
    require __DIR__ . '/../autoload.php'; // v6: lib/Cloud classes resolve as in production
    require __DIR__ . '/../lib/DiagnosticWorkflow.php';
    use WHMCS\Database\Capsule as DB;
    use SahdevCloud\Lib\DiagnosticWorkflow as W;
    use SahdevCloud\Lib\DiagnosticPolicy as P;
    use SahdevCloud\Lib\LiveChatToolService as T;
    DB::$db=new PDO('sqlite::memory:'); DB::$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    DB::$db->exec('CREATE TABLE tblsahdevcli_settings (diagnostic_policy_json TEXT,client_chat_tools_enabled INTEGER,tools_execution_enabled INTEGER,client_chat_tool_max_executions INTEGER)');
    DB::$db->exec('INSERT INTO tblsahdevcli_settings VALUES (NULL,1,1,2)');
    DB::$db->exec('CREATE TABLE tblsahdevcli_module_logs (id INTEGER PRIMARY KEY AUTOINCREMENT,source TEXT,level TEXT,message TEXT,ticket_id INTEGER,created_at TEXT)');
    foreach (['tblsahdevcli_diagnostic_state','tblsahdevcli_diagnostic_runs'] as $table) DB::$db->exec("CREATE TABLE $table (record_key TEXT PRIMARY KEY,payload TEXT,expires_at TEXT,created_at TEXT,updated_at TEXT)");
    DB::$db->exec('CREATE TABLE tblservers (id INTEGER PRIMARY KEY,hostname TEXT,ipaddress TEXT,nameserver1 TEXT,nameserver2 TEXT)');
    DB::$db->exec("INSERT INTO tblservers VALUES (1,'hosting.example.net','8.8.8.8','ns1.example.net','ns2.example.net')");
    DB::$db->exec('CREATE TABLE tblhosting (id INTEGER,userid INTEGER,domain TEXT,domainstatus TEXT,dedicatedip TEXT,assignedips TEXT,server INTEGER)');
    DB::$db->exec("INSERT INTO tblhosting VALUES (10,1,'example.com','Active','1.1.1.1','',1),(20,2,'secret.example.net','Active','8.8.4.4','',1)");
    DB::$db->exec('CREATE TABLE tblsahdevcli_providers (id INTEGER,is_active INTEGER,model_name TEXT)');
    DB::$db->exec("INSERT INTO tblsahdevcli_providers VALUES (1,1,'fixture'),(2,1,'fixture fallback')");
    $policy=P::defaults(); $policy['telemetry']=false; $policy['disabled_tools']=array_keys(T::getToolRegistry());
    function policy($p) { $q=DB::$db->prepare('UPDATE tblsahdevcli_settings SET diagnostic_policy_json=?');$q->execute([json_encode($p)]); }
    \SahdevCloud\Lib\AccountGateway::$dns = static function () { return ''; }; // no real DNS lookups in tests
    policy($policy); T::setEnabledOverride(true);
    $count=0;
    function expect($ok,$name) { global $count; $count++; if (!$ok) throw new RuntimeException($name); }
    expect(W::run('My site shows this error. What does it mean?','livechat',1,1,'message0',['pictures'=>true])===[],'A message with a picture is not asked for the address');
    $r=W::run('My website is not working','livechat',1,1,'message1');
    expect($r['status']==='clarification','Missing target asks clarification without AI');
    $r=W::run('example.com','livechat',1,1,'message2');
    expect($r['category']==='web' && $r['target']['host']==='example.com','Target-only follow-up retains issue');
    expect($r['configured_context']['services'][0]['service_id']===10,'Own service matched');
    expect($r['status']==='partial' && count($r['checks'])===2,'Disabled tools return unavailable without HTTP');
    expect(W::run('example.com','livechat',1,1,'message2')===$r,'Idempotent evidence replay');
    $follow=W::run('What about its SSL certificate?','livechat',1,1,'message2b');
    expect($follow['category']==='ssl' && $follow['target']['host']==='example.com','Changing check type retains explicit conversation target');
    expect(W::run('A different website is down','livechat',1,1,'message2c')['status']==='clarification','Different service does not inherit prior target');
    W::run('Check example.com','livechat',1,1,'message2d');
    expect(W::serviceContext('secret.example.net',1,false)['services']===[],'Other customer service not disclosed');
    expect(count(W::serviceContext('8.8.8.8',1,false)['services'])===1,'Shared server IP only matches authenticated customer services');
    DB::$db->exec('CREATE TABLE tbldomains (id INTEGER,userid INTEGER,domain TEXT,status TEXT,expirydate TEXT)');
    DB::$db->exec("INSERT INTO tbldomains VALUES (1,1,'registered.example.org','Active','2027-01-01'),(2,2,'private.example.org','Active','2027-01-01')");
    expect(count(W::serviceContext('registered.example.org',1,false)['registered_domains'])===1,'Owned registration without hosting is recognized');
    expect(W::serviceContext('private.example.org',1,false)['registered_domains']===[],'Other customer registration is private');
    expect(W::serviceContext('example.com',1,false,false,false)['services']===[],'Disabled service source suppresses enrichment');
    expect(P::isExcluded('example.com','Email support@example.com',(object)['tools_filter_emails'=>'support@*']),'Configured email exclusions are enforced locally');
    expect(P::isExcluded('sub.example.com','',(object)['tools_filter_domains'=>'*.example.com']),'Configured wildcard domain exclusion is retained');
    expect(W::run('example.com','livechat',2,1,'message1')===[],'Conversation state does not leak between sessions');
    $ip=W::run('8.8.8.8 is down','livechat',3,1,'message1');
    expect($ip['category']==='network' && $ip['checks'][0]['tool']==='toolsapi_ping','Bare IP outage uses reachability instead of website DNS');
    expect(W::run('Invoice for example.com','livechat',1,1,'message3')===[],'Billing message does not inherit diagnostics');
    $r=W::run('Check example.com and another.example.com','livechat',4,1,'message4');
    expect($r['status']==='clarification','Multiple targets require selection');
    $r=W::run('SSL check example.com','tickets',10,1,'reply1');
    expect($r['category']==='ssl' && count($r['checks'])===1,'Ticket workflow uses same recipes');
    $policy['emergency_stop']=true;policy($policy);
    expect(W::run('Check example.com','livechat',1,1,'message5')===[],'Emergency stop precedes cache and work');
    expect(!T::executeToolCall('toolsapi_ping',['host'=>'8.8.8.8'],1)['success'],'Executor independently enforces emergency stop');
    $policy['emergency_stop']=false;$policy['categories']=[];policy($policy);
    expect(W::run('SSL example.com','livechat',1,1,'message6')['status']==='disabled','Category disable enforced');
    $policy['categories']=P::defaults()['categories'];$policy['planner']='always';$policy['planner_provider']=1;$policy['planner_fallback']=2;policy($policy);
    $r=W::run('Check SSL example.com','livechat',1,1,'message7');
    // The planner runs only on Sahdev Cloud (covered in test_cloud_connector.php); unconnected, the recipe runs.
    expect(isset($r['planner_status']) && $r['usage']===[],'Without Sahdev Cloud the planner is unavailable and the recipe runs');
    DB::$denyLock=true;
    expect(W::run('Check example.com','livechat',1,1,'message8')['status']==='pending','Concurrent request does not execute');
    DB::$denyLock=false;
    $match=T::matchOperation('GET','/dns/example.com');
    expect($match['tool']==='toolsapi_dns_lookup' && $match['args']['domain']==='example.com','Manual concrete paths resolve to shared tool permissions');
    expect(T::matchOperation('POST','/dns/example.com')===null,'Wrong method cannot match shared GET tool');
    W::saveTurn('test-turn',['body_hash'=>'body','response'=>['success'=>true,'reply'=>'fixture']]);
    expect(W::getTurn('test-turn')['response']['reply']==='fixture','Request replay persists completed response');
    require __DIR__.'/../lib/ProviderPicker.php';
    require __DIR__.'/../lib/DiagnosticSettings.php';
    DB::$db->exec('ALTER TABLE tblsahdevcli_settings ADD COLUMN id INTEGER DEFAULT 1');
    DB::$db->exec("ALTER TABLE tblsahdevcli_providers ADD COLUMN name TEXT DEFAULT 'Fixture'");
    DB::$db->exec("ALTER TABLE tblsahdevcli_providers ADD COLUMN provider_type TEXT DEFAULT 'generic'");
    ob_start(); \SahdevCloud\Lib\DiagnosticSettings::render(); $html=ob_get_clean();
    expect(strpos($html,'diagnostics[emergency_stop]')!==false && strpos($html,'diagnostics[planner_provider]')===false,'Diagnostic settings render operational switches; the planner model is picked on the AI Models page');
    \SahdevCloud\Lib\DiagnosticSettings::save(['diagnostic_policy_present'=>1,'diagnostics'=>['planner_provider'=>1]]);
    expect(!P::get()['enabled'] && P::get()['categories']===[] && P::get()['planner_provider']===1,'Unchecked switches and categories persist as disabled');
    try { \SahdevCloud\Lib\DiagnosticSettings::save(['diagnostic_policy_present'=>1,'diagnostics'=>['planner_provider'=>999]]); throw new RuntimeException('Expected invalid provider rejection'); }
    catch (RuntimeException $e) { expect(P::get()['planner_provider']===1,'Invalid provider cannot overwrite saved route'); }
    $policy=P::defaults(); $policy['disabled_tools']=array_keys(T::getToolRegistry());policy($policy);
    $r=W::run('indiaremediesoverseas.com is not loading','livechat',100,1,'1');
    expect($r['category']==='web' && $r['checks'][0]['tool']==='toolsapi_dns_lookup','Reported not-loading wording starts DNS and web checks');
    $r=W::run('Can you check where it is pointing right now with A record IP share it','livechat',100,1,'2');
    expect($r['category']==='dns' && $r['target']['host']==='indiaremediesoverseas.com' && count($r['checks'])===1,'Reported follow-up keeps domain and selects only DNS');
    DB::$db->exec('UPDATE tblsahdevcli_settings SET client_chat_tools_enabled=0');
    W::run('Check example.com','livechat',100,1,'3');
    $last=json_decode(DB::$db->query('SELECT message FROM tblsahdevcli_module_logs ORDER BY id DESC LIMIT 1')->fetchColumn(),true);
    expect($last['reason']==='client_chat_tools_enabled_off','Disabled legacy switch logs its exact blocker');
    $blocks=\SahdevCloud\Lib\DiagnosticSettings::readiness(DB::table('tblsahdevcli_settings')->first(),$policy);
    expect(in_array('Enable Diagnostic Tool Calling in Live Chat is off',$blocks['livechat'],true),'Readiness exposes separate chat execution gate');
    $policy['logs_enabled']=false;policy($policy);
    $before=DB::$db->query('SELECT COUNT(*) FROM tblsahdevcli_module_logs')->fetchColumn();
    W::run('Check example.com','livechat',100,1,'4');
    T::executeToolCall('toolsapi_dns_lookup',['domain'=>'example.com'],100);
    expect(DB::$db->query('SELECT COUNT(*) FROM tblsahdevcli_module_logs')->fetchColumn()===$before,'Logging off suppresses both routing and executor events');
    $policy['logs_enabled']=true;policy($policy);
    \SahdevCloud\Lib\DiagnosticTrace::record('privacy_test',['api_key'=>'SECRET','message'=>'PRIVATE','body'=>'RAW','reason'=>'safe']);
    $last=DB::$db->query('SELECT message FROM tblsahdevcli_module_logs ORDER BY id DESC LIMIT 1')->fetchColumn();
    expect(strpos($last,'SECRET')===false && strpos($last,'PRIVATE')===false && strpos($last,'RAW')===false,'Trace excludes unknown secret-bearing fields');
    DB::$db->exec("INSERT INTO tblsahdevcli_module_logs (source,message,created_at) VALUES ('diagnostic_workflow','expired','2000-01-01'),('diagnostic_usage','expired usage','2000-01-01'),('billing','keep','2000-01-01')");
    $policy['logs_enabled']=false; $policy['logs_auto_cleanup']=false;policy($policy);
    expect(\SahdevCloud\Lib\DiagnosticTrace::automaticCleanup()===0,'Automatic cleanup can be disabled independently');
    expect(\SahdevCloud\Lib\DiagnosticTrace::cleanup(false,1)===1,'Cleanup honors batch cap while recording is off');
    $policy['logs_auto_cleanup']=true;policy($policy);
    expect(\SahdevCloud\Lib\DiagnosticTrace::automaticCleanup()===1,'Automatic retention still works with recording off');
    expect(DB::$db->query("SELECT COUNT(*) FROM tblsahdevcli_module_logs WHERE source='billing'")->fetchColumn()==1,'Retention preserves unrelated logs');
    expect(\SahdevCloud\Lib\DiagnosticTrace::cleanup(true,5000)>0,'Manual clear removes recent diagnostic rows');
    expect(DB::$db->query('SELECT COUNT(*) FROM tblsahdevcli_module_logs')->fetchColumn()==1,'Manual clear preserves unrelated logs');
    expect(P::normalize(['log_retention_days'=>1000])['log_retention_days']===90,'Retention is bounded');
    \SahdevCloud\Lib\DiagnosticSettings::save(['diagnostic_policy_present'=>1,'diagnostic_livechat_gate_present'=>1,'client_chat_tools_enabled'=>1,
        'diagnostics'=>['enabled'=>1,'livechat'=>1,'logs_enabled'=>1,'logs_auto_cleanup'=>1,'log_retention_days'=>14]]);
    expect(DB::table('tblsahdevcli_settings')->value('client_chat_tools_enabled')==1,'Tools page explicitly enables the canonical live-chat gate');
    expect(P::get()['logs_enabled'] && P::get()['logs_auto_cleanup'] && P::get()['log_retention_days']===14,'Log recording and retention persist through real settings save');
    \SahdevCloud\Lib\DiagnosticSettings::save(['diagnostic_policy_present'=>1,'diagnostic_livechat_gate_present'=>1,'diagnostics'=>['log_retention_days'=>14]]);
    expect(!P::get()['logs_enabled'] && !P::get()['logs_auto_cleanup'] && DB::table('tblsahdevcli_settings')->value('client_chat_tools_enabled')==0,'Unchecked log and execution switches persist as off');
    ob_start();\SahdevCloud\Lib\DiagnosticSettings::render();$html=ob_get_clean();
    $dom=new DOMDocument();libxml_use_internal_errors(true);$dom->loadHTML($html);$xpath=new DOMXPath($dom);
    expect($xpath->query('//button[@name="diagnostic_log_cleanup"]')->length===2 && $xpath->query('//input[@name="diagnostics[logs_enabled]"]')->length===1,'Rendered controls expose both cleanup actions and log toggle');

    // Which address a message is about.
    $hosts=static function($t){return array_column(W::entities($t),'host');};
    expect($hosts('wp-login.php gives an error.Please check example.com and error.log')===['example.com'],'File names and missing spaces are no addresses: '.json_encode($hosts('wp-login.php gives an error.Please check example.com and error.log')));
    expect($hosts('See Example.Com')===['example.com'],'A capitalised domain is still an address');
    expect($hosts('My emails.also bounce, see shop.example.com and a.co.uk')===['shop.example.com','a.co.uk'] && $hosts('my emails.also')===[],'A word is not a top-level domain: '.json_encode($hosts('My emails.also bounce, see shop.example.com and a.co.uk')));
    DB::$db->exec('ALTER TABLE tblsahdevcli_settings ADD COLUMN cloud_tlds TEXT');
    DB::$db->exec("UPDATE tblsahdevcli_settings SET cloud_tlds='com newending'");
    expect($hosts('a.newending, b.example.com, c.example.org')===['a.newending','b.example.com'],'Cloud\'s domain endings replace the built-in list: '.json_encode($hosts('a.newending, b.example.com, c.example.org')));
    DB::$db->exec("UPDATE tblsahdevcli_settings SET cloud_tlds=''");
    expect($hosts('a.newending, c.example.org')===['c.example.org'],'No Cloud list: the built-in one');
    $p=static function($t,$client=1,$any=false){$e=W::pick(W::entities($t),$client,$any);return $e?$e['target']:null;};
    expect($p('www.shop.test and https://shop.test/cart and me@shop.test')==='https://shop.test/cart','One site written three ways is one address');
    expect($p('shop.test is down, write to me@gmail.com')==='shop.test','A free mail address is not the site');
    expect($p('someone@gmail.com')==='gmail.com','A sole address is kept');
    expect($p('example.com shows an error, other-site.test does not')==='example.com','The customer\'s own domain wins');
    expect($p('one.test or two.test')===null && $p('one.test or two.test',1,true)==='one.test','Chat asks, a ticket uses the first');
    expect($p('example.com or secret.example.net',0)===null,'Nothing is assumed for a visitor');
    DB::$db->exec("CREATE TABLE tblconfiguration (setting TEXT,value TEXT)"); DB::$db->exec("INSERT INTO tblconfiguration VALUES ('SystemURL','https://billing.host.test/')");
    expect($p('https://billing.host.test/viewticket.php and shop.test')==='shop.test','The own WHMCS address is not the customer\'s site');
    expect(strpos(W::ownWords("It is down\nOn Mon, 1 Dec 2026, Support wrote:\n> see help.test"),'help.test')===false && strpos(W::ownWords("> only.quote"),'only.quote')!==false,'Quoted mail is left out, unless it is all there is');
    expect(W::intent('Since the move, emails to info@a.test bounce back')==='email' && W::intent('My e-mail stopped')==='email' && W::intent('Mails are not arriving')==='email' && W::intent('Is my website down?')==='web','Plural and hyphenated email words are email problems');
    $policy=P::defaults(); $policy['telemetry']=false; $policy['disabled_tools']=array_keys(T::getToolRegistry()); policy($policy);
    DB::$db->exec('UPDATE tblsahdevcli_settings SET client_chat_tools_enabled=1,tools_execution_enabled=1');
    $r=W::run('My website is not working','tickets',200,1,'a',['background'=>['thanks','shop.test was slow','old.test']]);
    expect($r['target']['host']==='shop.test','A ticket uses the newest earlier address: '.json_encode($r));
    expect(W::run('My website is not working','tickets',201,1,'a',['background'=>['hello'],'service_domain'=>'example.com'])['target']['host']==='example.com','A ticket uses its linked service');
    expect(W::run('My website is not working','tickets',202,1,'a',['background'=>['hello']])['status']==='clarification','Without any address the customer is asked');
    expect(W::run('Another website is not working','tickets',203,1,'a',['background'=>['shop.test'],'service_domain'=>'example.com'])['status']==='clarification','"Another website" does not reuse a known address');
    expect(W::run('My website shows this error','tickets',207,1,'a',['background'=>['hello'],'pictures'=>true])===[],'A ticket message with a picture is not asked for the address');
    expect(W::run('My website shows this error','tickets',208,1,'a',['background'=>['hello'],'service_domain'=>'example.com','pictures'=>true])['target']['host']==='example.com','A ticket with a picture still checks a known address');
    expect(W::carriesPicture('123456_error.PNG','') && W::carriesPicture('1_log.txt|2_shot.jpeg','') && W::carriesPicture('','see https://img.test/a/shot.webp?x=1 please'),'A picture attachment or picture link is recognised');
    expect(!W::carriesPicture('','My website is not working') && !W::carriesPicture('1_log.txt|2_png.zip','read png.example.com/notes'),'Other files and plain text are not pictures');
    expect(W::run('My website is down, I tried a different browser','tickets',206,1,'a',['background'=>['shop.test']])['target']['host']==='shop.test','A different browser is not a different website');
    $r=W::run('one.test and two.test are down','tickets',204,1,'a');
    expect($r['target']['host']==='one.test' && $r['also_mentioned_not_checked']===['two.test'] && strpos(W::promptBlock($r),'two.test')!==false,'The AI knows which address was not checked');
    $r=W::run('one.test and two.test are down','livechat',205,1,'a');
    expect($r['status']==='clarification','Chat still asks which one');
    expect(strpos($r['question'],'one.test, two.test')!==false,'The question names the addresses');
    expect((W::run('the second one','livechat',205,1,'b')['target']['host'] ?? '')==='two.test','"The second one" picks the offered address');
    W::run('one.test and two.test are down','livechat',207,1,'a');
    expect((W::run('three.test and four.test are still down','livechat',207,1,'b')['target']['host'] ?? '')==='three.test','A second unclear reply checks the first address instead of asking again');
    W::run('My website is not working','livechat',208,1,'a');
    expect(W::run('My website is still not working','livechat',208,1,'b')===[],'The no-address question is not repeated; the reply AI answers');
    W::run('Check example.com','livechat',209,1,'a');
    expect((W::run('Website example.com and another.example.com are down','livechat',209,1,'b')['target']['host'] ?? '')==='example.com','The site under discussion wins over extra addresses');

    // Sahdev Cloud picks and runs the tests.
    DB::$db->exec('UPDATE tblsahdevcli_settings SET client_chat_tools_enabled=1,tools_execution_enabled=1');
    $policy=P::defaults(); $policy['telemetry']=false; $policy['disabled_tools']=['toolsapi_ping']; policy($policy);
    $cloud=new class { public $sent=[]; public $reply=[]; public $fail=0;
        public function diagnose(array $body,int $timeout) { $this->sent[]=$body; if ($this->fail) throw new \Exception('staff text',$this->fail); return $this->reply; } };
    \SahdevCloud\Lib\Cloud\CloudProvider::$fake=$cloud;
    $cloud->reply=['status'=>'success','setting'=>'auto','method'=>'rules_ai','picked_by'=>'auto','raised_from'=>'rules','reasons'=>['The website answered HTTP 500.'],'outcome'=>'complete','note'=>null,
        'checks'=>[['tool'=>'toolsapi_http_headers','args'=>[],'success'=>true,'cached'=>false,'evidence'=>'{"finding":"HTTP 500"}','state'=>'problem','error_code'=>null,'elapsed_ms'=>90]]];
    $text='My website example.com is down, password: Hunter2secret';
    $r=W::run($text,'tickets',50,1,'reply:1',['signals'=>['priority'=>'High']]);
    expect($r['checks']===[['tool'=>'toolsapi_http_headers','success'=>true,'cached'=>false,'evidence'=>'{"finding":"HTTP 500"}']] && $r['status']==='complete' && $r['target']['host']==='example.com','Cloud checks keep the local result shape: '.json_encode($r));
    expect($r['method_line']==='Auto: Fast rules, raised to AI check: The website answered HTTP 500.','Status line says what happened: '.$r['method_line']);
    expect(strpos(W::promptBlock($r),'Fast rules')===false && strpos(W::promptBlock($r),'HTTP 500')!==false,'The AI sees the evidence, not how it was chosen');
    $b=$cloud->sent[0];
    expect($b['channel']==='tickets' && $b['intent']==='web' && $b['target']['host']==='example.com' && $b['signals']->priority==='High' && $b['disabled_tools']===['toolsapi_ping'] && !isset($b['method']) && $b['max_checks']===3,'Cloud gets the target, limits and local switches: '.json_encode($b));
    expect(strpos($b['text'],'Hunter2secret')===false,'Secrets do not leave WHMCS: '.$b['text']);
    W::run($text,'tickets',50,1,'reply:1');
    expect(count($cloud->sent)===1,'The same request reuses its evidence');
    W::run($text,'tickets',50,1,'reply:1',['method'=>'ai']);
    expect(count($cloud->sent)===2 && $cloud->sent[1]['method']==='ai','A changed method does not return the old evidence');
    W::run($text,'tickets',50,1,'reply:1',['automatic'=>true]);
    expect($cloud->sent[2]['channel']==='autopilot','Autopilot has its own setting');
    W::run('example.com website is down','livechat',51,1,'9');
    expect($cloud->sent[3]['channel']==='livechat' && $cloud->sent[3]['max_checks']===2,'Live chat keeps its own limit: '.json_encode($cloud->sent[3]));

    $cloud->fail=503; $n=count($cloud->sent);
    $r=W::run($text,'tickets',52,1,'reply:2');
    expect($r['status']==='unavailable' && $r['checks']===[] && strpos(json_encode($r),'staff text')===false,'An outage reports the tests as unavailable and runs nothing locally: '.json_encode($r));
    W::run($text,'tickets',52,1,'reply:2');
    expect(count($cloud->sent)===$n+2,'An outage is not remembered as evidence');
    $cloud->fail=422;
    expect(W::run($text,'tickets',53,1,'reply:3')['status']==='disabled','A refused address is not tested');

    $policy['disabled_tools']=array_keys(T::getToolRegistry()); policy($policy); // the local flow stays offline
    $cloud->fail=0; $cloud->reply=['status'=>'success','setting'=>'install','method'=>'install']; $n=count($cloud->sent);
    $r=W::run($text,'tickets',54,1,'reply:4');
    expect(count($r['checks'])===2 && !isset($r['method_line']),'On Today\'s way the local flow runs: '.json_encode($r));
    W::run($text,'tickets',54,1,'reply:5');
    expect(count($cloud->sent)===$n+1,'Cloud is not asked again for 5 minutes');
    W::run($text,'livechat',54,1,'6');
    expect(count($cloud->sent)===$n+2,'Each channel has its own answer');
    $cloud->reply=['status'=>'success','method'=>'rules','picked_by'=>'staff','outcome'=>'not_run','checks'=>[]];
    expect(W::run($text,'tickets',54,1,'reply:6',['method'=>'rules'])['method_line']==='Fast rules (chosen here).','A staff choice still goes to Cloud');
    DB::$db->exec('DELETE FROM tblsahdevcli_diagnostic_state'); $cloud->fail=404;
    expect(count(W::run($text,'tickets',55,1,'reply:7')['checks'])===2,'An older Cloud without the endpoint leaves the local flow');

    // Account looks: off by default; when on, the asking client's own cPanel account is read first (a fake WHM answers).
    foreach (['type','secure','port','username','password','accesshash','disabled'] as $column) DB::$db->exec("ALTER TABLE tblservers ADD COLUMN $column TEXT");
    DB::$db->exec("UPDATE tblservers SET type='cpanel',secure='on',username='root',accesshash='fake-token-for-tests',disabled=0");
    DB::$db->exec('ALTER TABLE tblhosting ADD COLUMN username TEXT');
    DB::$db->exec("UPDATE tblhosting SET username=CASE id WHEN 10 THEN 'alice' ELSE 'bob' END");
    // Loaded without its require_once lines, as test_monitor_engine.php does: they would declare the real ModuleLogger over the stub above.
    eval('?>' . preg_replace('/^\s*require_once [^\n]*\n/m', '', file_get_contents(__DIR__ . '/../lib/ServerTelemetryService.php')));
    $whm=[];
    \SahdevCloud\Lib\ServerTelemetryService::$curl=static function($url,$headers) use (&$whm) {
        parse_str((string)parse_url($url,PHP_URL_QUERY),$q); $whm[]=$q['cpanel_user'].' '.$q['cpanel_function'];
        $data=null;
        if ($q['cpanel_function']==='single_domain_data' && $q['cpanel_user']==='alice' && $q['domain']==='example.com') $data=['user'=>'alice','homedir'=>'/home/alice','documentroot'=>'/home/alice/public_html','type'=>'main_domain'];
        if ($q['cpanel_function']==='get_site_errors') $data=[['date'=>time()-30,'entry'=>'PHP Fatal error:  Allowed memory size of 1 bytes exhausted']];
        return [json_encode(['metadata'=>['result'=>1],'data'=>['uapi'=>$data===null?['status'=>0,'errors'=>['Not on this account.']]:['status'=>1,'data'=>$data]]]),200,''];
    };
    // The site itself and DNS are played too, so no request leaves the test.
    \SahdevCloud\Lib\AccountTransaction::$http=static function($url) { return [200,'<html>a page</html>']; };
    \SahdevCloud\Lib\AccountOps::$dns=static function($host) { return ['192.0.2.10']; };
    $accountTools=static function($r) { return array_values(array_filter(array_column($r['checks']??[],'tool'),static function($t){return strpos($t,'account_')===0;})); };
    expect(W::intent('We get error 503 on the shop')==='web' && W::intent('Internal Server Error on every page')==='web','Error 500 and 503 wording is a website question');
    expect(W::intent("Hi, I'm opening a saree shop in Ahmedabad and need a business website with my own domain and business email. Which hosting plan should I pick and what will it cost per year?")===''
        && W::intent('How much is a plan with SSL and email?')==='', 'A buying question is presales, not a fault to check');
    expect(W::intent('I bought a plan but my email is not working')==='email' && W::intent('Which plan fixes my slow website?')==='web', 'Fault wording beats buying words');
    $broken='example.com shows a 500 error';
    $r=W::run($broken,'tickets',60,1,'reply:a1');
    expect($whm===[] && $accountTools($r)===[],'Account looks are off by default: nothing is read');
    $policy['account_looks']=true; policy($policy);
    $r=W::run($broken,'tickets',60,1,'reply:a2');
    expect(array_slice(array_column($r['checks'],'tool'),0,4)===['account_findings','account_domain','account_site_answer','account_site_errors'] && count($r['checks'])===6,'Switched on: the account findings come first and the usual checks follow: '.json_encode(array_column($r['checks'],'tool')));
    expect(strpos(W::promptBlock($r),'PHP ran out of memory')!==false,'The finding reaches the reply AI');
    $whm=[]; $r=W::run($broken,'tickets',61,2,'reply:a3');
    expect($accountTools($r)===[] && !array_filter($whm,static function($c){return strpos($c,'alice ')===0;}),'Another client asking about that site reads nothing of it: '.json_encode($whm));
    $whm=[]; $r=W::run($broken,'livechat',62,0,'a4');
    expect($whm===[] && $accountTools($r)===[],'A guest reads nothing');
    \SahdevCloud\Lib\ServerTelemetryService::$curl=null; \SahdevCloud\Lib\AccountTransaction::$http=null; \SahdevCloud\Lib\AccountOps::$dns=null; $policy['account_looks']=false;

    $n=count($cloud->sent); $policy['emergency_stop']=true; policy($policy);
    expect(W::run($text,'tickets',56,1,'reply:8',['method'=>'ai'])===[] && count($cloud->sent)===$n,'The emergency stop wins over Cloud and staff');
    echo "Diagnostic workflow: $count checks passed\n";
}
