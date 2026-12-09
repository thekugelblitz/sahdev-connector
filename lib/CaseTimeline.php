<?php
namespace SahdevCloud\Lib;
use WHMCS\Database\Capsule;
require_once __DIR__ . '/CaseTimelineInterpreter.php';
require_once __DIR__ . '/CaseTimelineSources.php';

/** Bounded, read-only WHMCS context; writes only to Sahdev-owned tables. */
class CaseTimeline
{
    public static function layouts(): array
    {
        return ['case_timeline'=>'Case Timeline — preserved direction','timeline_plus'=>'T01 · Timeline Plus','timeline_lanes'=>'T02 · Three-Lane Case Desk','timeline_ledger'=>'T03 · Evidence Ledger','timeline_split'=>'T04 · Split Chronicle','timeline_ribbon'=>'T05 · Event Ribbon','timeline_journal'=>'T06 · Case Journal','timeline_milestones'=>'T07 · Case Milestones','timeline_map'=>'T08 · Evidence to Action'];
    }
    public static function schema(): void
    {
        if (!Capsule::schema()->hasTable('tblsahdevcli_case_profiles')) Capsule::schema()->create('tblsahdevcli_case_profiles', function($t){$t->increments('id');$t->string('name',100);$t->boolean('active')->default(false);$t->text('policy');});
        if (!Capsule::schema()->hasTable('tblsahdevcli_case_snapshots')) Capsule::schema()->create('tblsahdevcli_case_snapshots', function($t){$t->increments('id');$t->integer('ticket_id')->index();$t->string('source',80);$t->string('event_key',64)->unique();$t->text('payload');$t->dateTime('observed_at')->index();});
    }
    public static function validate(array $p): array
    {
        $out=[];
        foreach(['enabled','services','servers','domains','tools','messages','ai'] as $k) $out[$k]=filter_var($p[$k]??false,FILTER_VALIDATE_BOOLEAN);
        // Broader-context sources and their per-source AI opt-ins; missing keys keep existing policies unchanged (off).
        foreach(array_keys(self::extraSources()) as $k){$out[$k]=filter_var($p[$k]??false,FILTER_VALIDATE_BOOLEAN);$out['ai_'.$k]=filter_var($p['ai_'.$k]??false,FILTER_VALIDATE_BOOLEAN);}
        $out['related_days']=max(1,min(90,(int)($p['related_days']??30)));
        $out['limit']=max(5,min(100,(int)($p['limit']??30)));
        $out['days']=max(1,min(90,(int)($p['days']??14)));
        $out['presentation']=in_array($p['presentation']??'', ['highlights','excerpts'], true)?$p['presentation']:'highlights';
        return $out;
    }
    /** Optional sources => [event kind or null, context key or null]. */
    public static function extraSources(): array
    {
        return ['status_log'=>['status',null],'telemetry'=>[null,'server_health'],'incidents'=>['incident','incidents'],'related'=>[null,'related_tickets']];
    }
    public static function policy(): array
    {
        try { $r=Capsule::table('tblsahdevcli_case_profiles')->where('active',1)->orderBy('id')->first();return self::validate($r?(json_decode($r->policy,true)?:[]):[]); }
        catch(\Throwable $e){return self::validate([]);}
    }
    public static function clean(string $value): string
    {
        return mb_substr(self::redact(strip_tags(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'))),0,1500);
    }
    /** Secret redaction used by clean() and on everything Cloud mode sends for interpretation. */
    public static function redact(string $value): string
    {
        $value=preg_replace('/\bBearer\s+[^\s,;"}]+/i','Bearer [redacted]',$value);
        $value=ClientPin::mask($value); // 6.9.37: a customer PIN never leaves WHMCS
        $value=preg_replace('/\b(password|passwd|secret|token|authorization|api[_ -]?key)["\x27]?\s*[:=]\s*(?:"[^"\r\n]*"|\x27[^\x27\r\n]*\x27|[^\s,;}]+)/i','$1=[redacted]',$value);
        $value=preg_replace('/-----BEGIN [^-]*PRIVATE KEY-----[\s\S]*?(?:-----END [^-]*PRIVATE KEY-----|$)/','[private key redacted]',$value);
        return preg_replace('~https?://[^\s/@]+:[^\s/@]+@~i','https://[redacted]@',$value);
    }
    public static function capture(int $ticketId,string $source,string $eventKey,array $data): void
    {
        try {
            $p=self::policy();if(!$p['enabled']||!$p['tools']||$ticketId<1)return;
            $payload=['status'=>self::clean((string)($data['status']??'unknown')),'summary'=>self::clean((string)($data['summary']??''))];
            $payload['presentation']=self::toolPresentation((string)($data['summary']??''),$payload['status']);
            $evidence=json_decode((string)($data['summary']??''),true);
            if(is_array($evidence)&&!empty($evidence['observed_at']))$data['observed_at']=$evidence['observed_at'];
            $observed=!empty($data['observed_at'])?strtotime((string)$data['observed_at']):false;
            if($observed!==false&&$observed<time()-$p['days']*86400)return;
            // insertOrIgnore preserves the original timestamp when a cached run is read again.
            Capsule::table('tblsahdevcli_case_snapshots')->insertOrIgnore(['ticket_id'=>$ticketId,'source'=>substr($source,0,80),'event_key'=>hash('sha256',$ticketId.':'.$source.':'.$eventKey),'payload'=>json_encode($payload,JSON_INVALID_UTF8_SUBSTITUTE),'observed_at'=>date('Y-m-d H:i:s',$observed===false?time():min(time(),$observed))]);
            self::prune($p['days']);
        }catch(\Throwable $e){ /* Timeline storage must not break support or tools. */ }
    }
    /** Bounded cleanup, also available manually when collection is disabled. */
    public static function prune(int $days): int
    {
        $ids=Capsule::table('tblsahdevcli_case_snapshots')->where('observed_at','<',date('Y-m-d H:i:s',time()-max(1,min(90,$days))*86400))->limit(500)->pluck('id')->all();
        return $ids ? Capsule::table('tblsahdevcli_case_snapshots')->whereIn('id',$ids)->delete() : 0;
    }
    /** Complete JSON within a byte budget; never cut through an event or JSON string. */
    public static function promptBlock(int $ticketId, bool $includeTools = true): string
    {
        $p=self::policy();if(!$p['enabled']||!$p['ai'])return '';
        $data=self::read($ticketId, $includeTools);
        // Each optional source reaches the prompt only with its own AI opt-in.
        foreach(self::extraSources() as $key=>$map){
            if($p['ai_'.$key])continue;
            if($map[0]!==null)$data['events']=array_values(array_filter($data['events'],static function($e)use($map){return ($e['kind']??'')!==$map[0];}));
            if($map[1]!==null)unset($data['context'][$map[1]]);
        }
        // Incidents reach the AI only when staff shared them ("Let AI mention it" in the Incident Center).
        if(!empty($data['context']['incidents'])){
            $shared=array_column(array_filter($data['context']['incidents'],static function($i){return !empty($i['shared']);}),'number');
            $data['context']['incidents']=array_values(array_filter($data['context']['incidents'],static function($i){return !empty($i['shared']);}));
            if(!$data['context']['incidents'])unset($data['context']['incidents']);
            $data['events']=array_values(array_filter($data['events'],static function($e)use($shared){return ($e['kind']??'')!=='incident'||in_array(substr((string)($e['source']??''),16),$shared,true);}));
        }
        foreach($data['events'] as &$event)unset($event['excerpt'],$event['highlights'],$event['basis']);
        unset($event);
        do {
            $json=json_encode($data,JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
            if(strlen($json)<=12000)return $json;
            $data['truncated']=true;
        } while(array_shift($data['events'])!==null);
        return json_encode(['notice'=>'Timeline context exceeds the size budget; inspect the ticket timeline.']);
    }
    /** Staff display: read() plus badges, readable titles and the current-state summary. Not used for AI context. */
    public static function view(int $ticketId): array
    {
        $cloud=self::cloudMode();
        return self::interpretOnCloud(self::collect($ticketId,true,$cloud),$cloud,true);
    }
    public static function read(int $ticketId, bool $includeTools = true): array
    {
        $cloud=self::cloudMode();
        return self::interpretOnCloud(self::collect($ticketId,$includeTools,$cloud),$cloud,false);
    }

    /** Time of the last failed Cloud call: an outage costs one timeout a minute, not one per ticket of a cron run. */
    private static $cloudFailed=0;

    /** [CloudProvider|null, settings]: interpretation runs only on Sahdev Cloud; without it the timeline is shown plain. */
    private static function cloudMode(): array
    {
        try {
            $s=Capsule::table('tblsahdevcli_settings')->first();
            if(!$s)return [null,(object)[]];
            return [self::$cloudFailed>time()-60?null:Cloud\CloudProvider::forSettings((array)$s),$s];
        }catch(\Throwable $e){return [null,(object)[]];}
    }
    /** Customer text that leaves WHMCS for Cloud (timeline, diagnostics): secrets redacted, and PII scrubbed as for AI context when compliance mode is on. */
    public static function outbound(string $text,$settings): string
    {
        $text=self::redact($text);
        return !empty($settings->compliance_mode)||!empty($settings->pii_scrub_enabled)?TicketDataExtractor::scrubPII($text,$settings):$text;
    }
    private static function messageEvent(string $raw,bool $staff,bool $opening,array $cloud): array
    {
        // Plain text (v5's first step, first 12000 characters) is redacted, so a secret cannot swallow a line break.
        return ['__interpret'=>['type'=>'message','text'=>self::outbound(CaseTimelineInterpreter::plainText($raw),$cloud[1]),'staff'=>$staff,'opening'=>$opening]];
    }
    private static function toolEvent(string $summary,string $status,array $cloud): array
    {
        // shortcut: summaries over 200 KB are cut (and then read as incomplete JSON); raise with Cloud's limit if real tools exceed it.
        return ['__interpret'=>['type'=>'tool','summary'=>mb_substr(self::outbound($summary,$cloud[1]),0,200000),'status'=>$status]];
    }
    /** capture(): the stored presentation. In Cloud mode a failed call stores none, and read() interprets the stored summary later. */
    private static function toolPresentation(string $summary,string $status): ?array
    {
        $cloud=self::cloudMode();
        $e=self::interpretOnCloud(['enabled'=>true,'events'=>[self::toolEvent($summary,$status,$cloud)],'context'=>[],'notice'=>''],$cloud,false)['events'][0];
        return isset($e['title'])?['title'=>$e['title'],'highlights'=>$e['highlights']??[],'summary'=>$e['summary']??'']:null;
    }
    /** One Cloud call for every marked event (plus badges and current state for the staff view). Cloud down: v5 base labels and a notice. */
    private static function interpretOnCloud(array $out,array $cloud,bool $decorate): array
    {
        if(empty($out['enabled'])){if($decorate)$out['state']=[];return $out;}
        if(!$decorate&&!array_filter($out['events'],static function($e){return isset($e['__interpret']);}))return $out;
        if($cloud[0])try {
            $r=$cloud[0]->timeline(['enabled'=>true,'decorate'=>$decorate,'timezone'=>date_default_timezone_get(),'context'=>(object)$out['context'],'events'=>$out['events']]);
            if(is_array($r['events']??null)&&count($r['events'])===count($out['events'])){
                $out['events']=$r['events'];
                if($decorate)$out['state']=is_array($r['state']??null)?$r['state']:[];
                return $out;
            }
        }catch(\Throwable $e){ /* falls through to the plain timeline */ }
        $why=$cloud[0]||self::$cloudFailed>time()-60?'Sahdev Cloud is unreachable, so timeline highlights and badges are not shown.':'Timeline highlights and badges need Sahdev Cloud. '.Cloud\CloudProvider::NOT_CONNECTED;
        if($cloud[0])self::$cloudFailed=time();
        foreach($out['events'] as &$e)unset($e['__interpret']);
        unset($e);
        $out['notice']=trim($out['notice'].' '.$why);
        if($decorate)$out['state']=[];
        return $out;
    }
    private static function collect(int $ticketId, bool $includeTools, array $cloud): array
    {
        $p=self::policy();$out=['enabled'=>$p['enabled'],'events'=>[],'context'=>[],'notice'=>''];
        if(!$includeTools)$p['tools']=false;
        if(!$p['enabled']||$ticketId<1)return $out;
        try {
            $ticketFields=['id','userid','date','status','urgency','service'];
            if($p['messages'])$ticketFields[]='message';
            $ticket=Capsule::table('tbltickets')->where('id',$ticketId)->first($ticketFields);
            if(!$ticket)return $out;
            $out['context']=['status'=>$ticket->status,'priority'=>$ticket->urgency,'read_at'=>date('Y-m-d H:i:s')];
            $out['presentation']=$p['presentation'];
            $out['events'][]=array_merge(['at'=>$ticket->date,'source'=>'WHMCS ticket','kind'=>'client','status'=>'reported','summary'=>'Ticket opened','title'=>'Request opened'], $p['messages']?self::messageEvent((string)$ticket->message,false,true,$cloud):[]);
            $replyFields=['id','date','admin'];if($p['messages'])$replyFields[]='message';
            foreach(Capsule::table('tblticketreplies')->where('tid',$ticketId)->orderBy('date','desc')->orderBy('id','desc')->limit($p['limit'])->get($replyFields) as $r)$out['events'][]=array_merge(['at'=>$r->date,'source'=>'WHMCS reply #'.$r->id,'kind'=>empty($r->admin)?'client':'staff','status'=>'reported','summary'=>empty($r->admin)?'Client reply received':'Staff reply recorded','title'=>empty($r->admin)?'Client update':'Staff update'], $p['messages']?self::messageEvent((string)$r->message,!empty($r->admin),false,$cloud):[]);
            try { if($p['services']&&(int)$ticket->userid>0){
                $q=Capsule::table('tblhosting')->where('userid',$ticket->userid);
                // Only the explicitly linked service, not arbitrary services belonging to another client.
                $service=(string)$ticket->service;
                if(preg_match('/^(?:S)?([0-9]+)$/',$service,$m)){
                    $h=$q->where('id',(int)$m[1])->first(['id','domain','domainstatus','server','dedicatedip']);
                    if($h){$out['context']['hosting']=['id'=>$h->id,'domain'=>$h->domain,'status'=>$h->domainstatus,'recorded_ip'=>$h->dedicatedip];
                        if($p['telemetry']){$health=CaseTimelineSources::serverHealth((int)$h->server);if($health)$out['context']['server_health']=$health;}
                        if($p['servers']){$s=Capsule::table('tblservers')->where('id',$h->server)->first(['name','hostname','ipaddress','nameserver1','nameserver2','nameserver3','nameserver4']);if($s)$out['context']['server']=(array)$s;}
                    }
                }
            }}catch(\Throwable $e){$out['notice']='Some account context is unavailable; tool observations are still listed separately.';}
            try {
                if($p['domains']&&(int)$ticket->userid>0){
                    $q=Capsule::table('tbldomains')->where('userid',$ticket->userid);$d=null;
                    if(preg_match('/^D([0-9]+)$/',(string)$ticket->service,$m))$d=$q->where('id',(int)$m[1])->first(['domain','status','expirydate']);
                    elseif(isset($out['context']['hosting']['domain']))$d=$q->where('domain',$out['context']['hosting']['domain'])->first(['domain','status','expirydate']);
                    if($d)$out['context']['domain']=(array)$d;
                }
            }catch(\Throwable $e){$out['notice']='Domain registration context is unavailable; other dated observations are retained.';}
            if($p['tools'])foreach(Capsule::table('tblsahdevcli_case_snapshots')->where('ticket_id',$ticketId)->where('observed_at','>=',date('Y-m-d H:i:s',time()-$p['days']*86400))->orderBy('observed_at','desc')->orderBy('id','desc')->limit($p['limit'])->get() as $r){$d=json_decode($r->payload,true)?:[];$out['events'][]=array_merge(['at'=>$r->observed_at,'source'=>$r->source,'kind'=>'tool','status'=>$d['status']??'unknown','snapshot_id'=>$r->id],is_array($d['presentation']??null)?$d['presentation']:self::toolEvent((string)($d['summary']??''),(string)($d['status']??'unknown'),$cloud));}
            if($p['status_log'])$out['events']=array_merge($out['events'],CaseTimelineSources::statusLog($ticketId,$p['limit']));
            if($p['incidents']&&($incidents=CaseTimelineSources::incidents($ticketId))){
                $out['context']['incidents']=$incidents;
                foreach($incidents as $i)$out['events'][]=['at'=>$i['detected_at'],'source'=>'Sahdev incident '.$i['number'],'kind'=>'incident','status'=>strtolower($i['status']),'title'=>'Incident detected','summary'=>$i['title'].' ('.$i['tickets'].' tickets)','highlights'=>[$i['title'].' ('.$i['tickets'].' tickets)']];
            }
            if($p['related']&&(int)$ticket->userid>0&&($related=CaseTimelineSources::relatedTickets((int)$ticket->userid,$ticketId,$p['related_days'])))$out['context']['related_tickets']=$related;
            usort($out['events'],static function($a,$b){return strcmp($a['at'],$b['at']);});
            $out['events']=array_slice($out['events'],-$p['limit']);
        }catch(\Throwable $e){$out['notice']='Some timeline sources are unavailable; missing evidence is not a successful check.';}
        return $out;
    }
}
