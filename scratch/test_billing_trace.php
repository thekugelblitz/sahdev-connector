<?php
// Copilot's activity log search and Trace billing, on real SQL (SQLite, or the disposable MySQL test database).
// Every client below is invented and shows one kind of billing confusion.
require __DIR__.'/copilot_database_fixture.php';
use WHMCS\Database\Capsule as DB;
use WHMCS\Database\Schema;
use SahdevCloud\Lib\CopilotDatabasePolicy as Policy;
use SahdevCloud\Lib\SafeOpsService as Safe;

error_reporting(E_ALL);
set_error_handler(function($level,$message,$file,$line){if($level & error_reporting())throw new ErrorException($message,0,$level,$file,$line);});
$checks=0;
function expect($ok,$message){global $checks;$checks++;if(!$ok)throw new RuntimeException($message);}
function policy($value){DB::table('tblsahdevcli_settings')->where('id',1)->update(['copilot_database_policy_json'=>json_encode($value)]);}
function client($id,$credit='0.00'){DB::table('tblclients')->insert(['id'=>$id,'firstname'=>'C'.$id,'credit'=>$credit,'currency'=>1]);}
function invoice($id,$client,$status,$total,$more=[]){
    DB::table('tblinvoices')->insert($more+['id'=>$id,'userid'=>$client,'status'=>$status,'date'=>'2026-10-01','subtotal'=>$total,'tax'=>'0.00','tax2'=>'0.00','credit'=>'0.00','total'=>$total]);
    DB::table('tblinvoiceitems')->insert(['invoiceid'=>$id,'userid'=>$client,'description'=>'Hosting','amount'=>$more['subtotal']??$total]);
}
function pay($client,$invoice,$in,$out='0.00',$more=[]){DB::table('tblaccounts')->insert($more+['userid'=>$client,'invoiceid'=>$invoice,'date'=>'2026-10-02 10:00:00','gateway'=>'stripe','transid'=>'t'.$client.'-'.$invoice.'-'.$in.'-'.$out,'amountin'=>$in,'amountout'=>$out]);}
function note($client,$invoice,$in,$out,$id){pay($client,$invoice,$in,$out,['gateway'=>'','transid'=>'','billingnoteid'=>$id]);}
function credit($client,$amount,$text){DB::table('tblcredit')->insert(['clientid'=>$client,'date'=>'2026-10-03','description'=>$text,'amount'=>$amount]);}
function trace($params,$admin=1){$r=Safe::handleOperationRequest('billing_trace',$params,$admin,$admin);if(empty($r['success']))throw new RuntimeException('Trace failed: '.$r['error']);return $r;}
function titles($params,$admin=1){return array_map(function($f){return $f['level'].': '.$f['title'];},trace($params,$admin)['data']['findings']);}
function finds($params,$expected,$message){$got=titles($params);sort($got);sort($expected);expect($got===$expected,$message.'; got '.json_encode($got));}
function refused($action,$params,$admin,$fragment){$r=Safe::handleOperationRequest($action,$params,$admin,$admin);expect(empty($r['success'])&&strpos($r['error'],$fragment)!==false,'Expected refusal "'.$fragment.'"; got '.json_encode($r));}

DB::$db->exec('CREATE TABLE tblcurrencies (id INTEGER PRIMARY KEY,code TEXT)');
DB::table('tblcurrencies')->insert(['id'=>1,'code'=>'USD']);

// --- Off until a role is given access; the role's own scope applies.
refused('activity_search',[],1,'Database access denied');
refused('billing_trace',['client_id'=>12],1,'Trace billing needs read access');
$rules=[];
foreach(Policy::resources() as $name=>$definition)$rules[$name]=Policy::normalizeRule($name,['operations'=>array_fill_keys($definition['ops'],true),'read_fields'=>$definition['read'],'write_fields'=>$definition['write'],'limit'=>3]);
$config=['enabled'=>true,'roles'=>[1=>$rules,2=>$rules]];
foreach($config['roles'][2] as $name=>$rule)if(Policy::resources()[$name]['owner'])$config['roles'][2][$name]['client_ids']=[100];
policy($config);
foreach(['transactions','invoice_items','activity_log'] as $name)expect(Policy::resources()[$name]['ops']===['select']&&Policy::resources()[$name]['write']===[],$name.' is read only');
foreach(['transactions','invoice_items','activity_log'] as $name)expect(empty(Safe::handleOperationRequest('database_plan',['resource'=>$name,'operation'=>'update','record_id'=>1,'values_json'=>'{"description":"x"}'],1,1)['success']),'No change plan for '.$name);

// --- Nothing wrong: money, credit and notes that add up, on both WHMCS generations.
client(100,'0.00');
invoice(1001,100,'Paid','10.10');pay(100,1001,'10.10');
invoice(1002,100,'Paid','20.00');note(100,1002,'20.00','0.00',51);                                   // 9: credit used is a credit note
invoice(1003,100,'Paid','15.00',['subtotal'=>'20.00','credit'=>'5.00']);pay(100,1003,'15.00');        // 8: credit used lowers the total
invoice(1004,100,'Cancelled','30.00');note(100,1004,'30.00','0.00',52);
invoice(1005,100,'Refunded','12.00');pay(100,1005,'12.00');pay(100,1005,'0.00','12.00');note(100,1005,'12.00','0.00',53);
invoice(1006,100,'Unpaid','40.00');invoice(1007,100,'Draft','99.00',['subtotal'=>'90.00']);
invoice(1008,100,'Paid','11.80',['subtotal'=>'10.00','tax'=>'1.80']);pay(100,1008,'11.80');
credit(100,'25.00','Add funds');credit(100,'-20.00','Credit Applied to Invoice #1002');credit(100,'-5.00','Credit Applied to Invoice #1003');
$clean=trace(['client_id'=>100]);
expect($clean['data']['findings']===[]&&$clean['data']['not_checked']===[],'A clean account has no findings: '.json_encode($clean['data']['findings']));
expect($clean['data']['totals']['still_owed']==='40.00 USD','What is owed counts unpaid invoices only: '.json_encode($clean['data']['totals']));
expect($clean['data']['totals']['payments']==='48.90 USD'&&$clean['data']['totals']['credit_notes']==='62.00 USD','Notes are never counted as payments');
expect($clean['result_cards'][0]['rows'][0]['cells'][0]['text']==='OK','A clean trace says so instead of an empty table');
$dates=array_column($clean['data']['timeline'],'date');$sorted=$dates;sort($sorted);expect($dates===$sorted,'The timeline runs from old to new');

// --- One client per problem.
client(101);invoice(1011,101,'Paid','50.00');pay(101,1011,'30.00');
finds(['client_id'=>101],['Problem: Marked Paid but money is missing'],'Short payment');
expect(strpos(trace(['client_id'=>101])['data']['findings'][0]['detail'],'20.00 USD is missing')!==false,'The missing amount is exact');
client(102);invoice(1021,102,'Unpaid','50.00');pay(102,1021,'50.00');
finds(['invoice_id'=>1021],['Problem: Covered in full but still Unpaid'],'Paid but still unpaid');
client(103);invoice(1031,103,'Paid','50.00');pay(103,1031,'50.00','0.00',['transid'=>'ch_1']);pay(103,1031,'50.00','0.00',['transid'=>'ch_1']);
finds(['client_id'=>103],['Problem: Paid too much, not given back','Problem: Same payment recorded 2 times'],'Double payment');
client(104,'5.00');invoice(1041,104,'Paid','50.00');pay(104,1041,'55.00');credit(104,'5.00','Invoice #1041 Overpayment');
finds(['client_id'=>104],['Info: Paid too much, kept as credit'],'Overpayment that became credit');
client(114,'5.00');invoice(1141,114,'Paid','50.00');pay(114,1141,'55.00');credit(114,'5.00','Invoice #11410 Overpayment');
finds(['client_id'=>114],['Problem: Paid too much, not given back'],'Credit for invoice #11410 is not credit for #1141');
client(105);invoice(1051,105,'Paid','50.00');pay(105,1051,'50.00');pay(105,1051,'0.00','20.00');
finds(['client_id'=>105],['Info: Paid, with a refund'],'Part refund');
client(106);invoice(1061,106,'Cancelled','50.00');pay(106,1061,'50.00');
finds(['client_id'=>106],['Problem: Cancelled, but money was kept'],'Cancelled after payment');
client(107);invoice(1071,107,'Refunded','50.00');pay(107,1071,'50.00');pay(107,1071,'0.00','70.00');
finds(['client_id'=>107],['Check: Refunds are higher than payments'],'Refund above payment');
client(108);invoice(1081,108,'Unpaid','50.00');pay(108,0,'50.00');pay(108,0,'7.00');pay(108,0,'0.00','3.00');
finds(['client_id'=>108],['Check: Payment on no invoice','Check: Payment on no invoice','Check: Refund on no invoice'],'Unlinked money');
finds(['invoice_id'=>1081],['Check: Payment on no invoice'],'For one invoice only the payment that would settle it');
client(109,'9.00');credit(109,'4.00','Goodwill');
finds(['client_id'=>109],['Check: Credit history and balance differ'],'Credit drift');
client(110,'-1.00');credit(110,'-1.00','Mistake');
finds(['client_id'=>110],['Problem: Credit balance below zero'],'Negative credit');
client(111);client(112);invoice(1111,111,'Paid','50.00');pay(112,1111,'50.00');
finds(['client_id'=>111],['Problem: Recorded under another client'],'Payment of another client, seen from the invoice');
finds(['client_id'=>112],['Problem: Paid on another client\'s invoice'],'Payment of another client, seen from the payer');
client(113);pay(113,987654,'5.00');invoice(1131,113,'Paid','50.00',['subtotal'=>'45.00']);pay(113,1131,'50.00');
finds(['client_id'=>113],['Check: Invoice not found','Check: Total does not match its parts'],'Deleted invoice and wrong total');
client(115);invoice(1151,115,'Unpaid','50.00');DB::table('tblinvoiceitems')->insert(['invoiceid'=>1151,'userid'=>115,'description'=>'Extra','amount'=>'1.00']);
finds(['client_id'=>115],['Check: Lines do not add up to the subtotal'],'Lines against subtotal');
client(116);invoice(1161,116,'Paid','50.00');pay(116,1161,'60.00');note(116,1161,'0.00','10.00',77);
finds(['client_id'=>116],[],'WHMCS 9: a debit note moves an overpayment to credit');

// As seen on a live WHMCS 9: a late fee is a debit note, one mistake credited it six times, and an overpayment goes back to credit.
client(117);invoice(1171,117,'Unpaid','898.48');note(117,1171,'0.00','53.01',5);foreach(range(1,6) as $n)note(117,1171,'53.01','0.00',10+$n);
finds(['client_id'=>117],['Check: Same credit note amount applied 6 times'],'Repeated credit notes');
expect(trace(['client_id'=>117])['data']['totals']['still_owed']==='633.43 USD','The balance equals the one WHMCS shows');
client(118);invoice(1181,118,'Unpaid','2.94');note(118,1181,'0.00','0.59',4);foreach(range(1,6) as $n)note(118,1181,'0.59','0.00',20+$n);
finds(['client_id'=>118],['Check: Same credit note amount applied 6 times','Problem: Covered in full but still Unpaid','Problem: Credited more than the total'],'Credited above the total');
expect(strpos(json_encode(trace(['client_id'=>118])['data']['findings']),'Refund it')===false,'No refund is suggested when no cash came in');
client(119,'244.28');credit(119,'244.28','Add funds');invoice(1191,119,'Paid','259.60');note(119,1191,'244.28','0.00',9968);pay(119,1191,'259.60');note(119,1191,'0.00','244.28',9969);credit(119,'-244.28','Fund Credit Note 9968 for Invoice #1191');credit(119,'244.28','Invoice #1191 Overpayment');
finds(['client_id'=>119],[],'Credit used, then paid by card, then credited back');
expect(strpos(json_encode(trace(['client_id'=>119])['result_cards'],JSON_UNESCAPED_SLASHES),'billing/billingnote/debit/9969')!==false,'Notes link to their own page');
client(120);invoice(1201,120,'Cancelled','30.00');pay(120,1201,'30.00','0.00',['gateway'=>'','transid'=>'','description'=>'Applied Credit Note']);
finds(['client_id'=>120],[],'A note is known by its text when it has no number');
invoice(1202,120,'Cancelled','30.00');pay(120,1202,'30.00','0.00',['gateway'=>'','transid'=>'pay_1','description'=>'Invoice Payment']);
finds(['client_id'=>120],['Problem: Cancelled, but money was kept'],'A payment without a gateway name is still a payment');

// --- Arguments, scope and missing access.
refused('billing_trace',[],1,'client ID or an invoice ID');
refused('billing_trace',['invoice_id'=>1011,'client_id'=>100],1,'not found');
refused('billing_trace',['client_id'=>101],2,'not found');
refused('billing_trace',['invoice_id'=>1011],2,'not found');
expect(titles(['client_id'=>100],2)===[],'A scoped role can trace its own client');
$narrow=$config;$narrow['roles'][1]['credit_ledger']['operations']['select']=false;$narrow['roles'][1]['invoice_items']['read_fields']=['id'];policy($narrow);
$part=trace(['client_id'=>104]);
expect(count($part['data']['not_checked'])===2&&$part['data']['findings'][0]['title']==='Paid too much'&&$part['data']['findings'][0]['level']==='Check','Without the credit history it says what is unknown instead of guessing');
$narrow=$config;$narrow['roles'][1]['transactions']['read_fields']=array_values(array_diff($narrow['roles'][1]['transactions']['read_fields'],['billingnoteid']));policy($narrow);
refused('billing_trace',['client_id'=>100],1,'billingnoteid');
Schema::$missing=['tblaccounts.billingnoteid'];
expect(!in_array('billingnoteid',Policy::readFields(1,'transactions'),true)&&titles(['client_id'=>101])===['Problem: Marked Paid but money is missing'],'WHMCS 8 has no note column and still traces');
Schema::$missing=[];policy($config);
$tables=['tblinvoices','tblaccounts','tblcredit','tblclients','tblinvoiceitems'];
$state=function()use($tables){return md5(json_encode(array_map(function($t){return DB::table($t)->orderBy('id')->get()->toArray();},$tables)));};
$before=$state();foreach([100,103,111] as $id)trace(['client_id'=>$id]);expect($state()===$before,'Tracing changes nothing');

// --- Activity log.
$day=function($days){return date('Y-m-d',strtotime("-$days days"));};
$log=function($days,$user,$client,$text)use($day){DB::table('tblactivitylog')->insert(['date'=>$day($days).' 09:00:00','user'=>$user,'userid'=>$client,'description'=>$text,'ipaddr'=>'192.0.2.1']);};
$log(90,'Priya',100,'Credit removed 100%');$log(40,'System',0,'Cron ran');
$log(3,'Priya',100,'Modified Invoice - Invoice ID: 1001');$log(2,'Arun',101,'Modified Invoice - Invoice ID: 1011');
$log(1,'Arun',100,'Service password: hunter2secret and "api_key":"abcd1234" set');
$search=function($params,$admin=1){$r=Safe::handleOperationRequest('activity_search',$params,$admin,$admin);if(empty($r['success']))throw new RuntimeException($r['error']);return $r;};
expect($search([])['data']['total']===3,'Without a client or dates: the last 30 days');
expect($search(['client_id'=>100])['data']['total']===3,'One client: the whole history');
expect($search(['done_by'=>'priya','from'=>$day(100)])['data']['total']===1+1,'By person');
expect($search(['search'=>'Invoice ID: 1001'])['data']['total']===1,'By text');
expect($search(['search'=>'100%','from'=>$day(100)])['data']['total']===1&&$search(['search'=>'%','client_id'=>101])['data']['total']===0,'% is an ordinary character');
expect($search(['from'=>$day(40),'to'=>$day(3)])['data']['total']===2,'Both days of a range count');
$secret=$search(['client_id'=>100]);
expect(strpos(json_encode($secret),'hunter2secret')===false&&strpos(json_encode($secret),'abcd1234')===false,'Passwords and keys never leave the log search');
expect(strpos(json_encode(Safe::handleOperationRequest('database_select',['resource'=>'activity_log'],1,1)),'hunter2secret')===false,'nor the plain record query');
expect(strpos($secret['result_cards'][0]['rows'][0]['cells'][3]['url'],'clientssummary.php?userid=100')!==false,'Log lines link to the client');
expect($search([],2)['data']['total']===2,'A scoped role sees its own clients\' lines only');
refused('activity_search',['from'=>'2026-02-31'],1,'Dates must look like');
refused('activity_search',['from'=>"2026-01-01' OR 1=1"],1,'Dates must look like');
$narrow=$config;$narrow['roles'][1]['activity_log']['read_fields']=['id','date','description'];policy($narrow);
refused('activity_search',['done_by'=>'Priya'],1,'may not read');
expect(strpos(json_encode($search([])),'192.0.2.1')===false,'IP addresses stay private when not granted');
policy($config);
$payments=Safe::handleOperationRequest('database_select',['resource'=>'transactions','filters_json'=>'{"invoiceid":1011}'],1,1);
expect($payments['data']['total']===1&&strpos(json_encode($payments['result_cards'],JSON_UNESCAPED_SLASHES),'invoices.php?action=edit&id=1011')!==false,'Payments of an invoice are listed with its link');
expect(DB::table('tblsahdevcli_ops_events')->where('event','read')->count()>0,'Reads are in Copilot\'s own log');
echo "PASS: $checks Copilot billing trace and activity log checks.\n";
