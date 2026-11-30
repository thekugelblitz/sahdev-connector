(function () {
    'use strict';
    var panel=document.getElementById('sahdev-ai-panel'), pane=document.getElementById('rm-pane-analysis');
    if(!panel||!pane)return;
    var names=['case_timeline','timeline_plus','timeline_lanes','timeline_ledger','timeline_split','timeline_ribbon','timeline_journal','timeline_milestones','timeline_map'];
    var mode=names.find(function(n){return panel.classList.contains('sdv-layout-'+n);});if(!mode)return;
    pane.classList.add('sdv-case-workspace');
    // Move existing controls, retaining IDs, event handlers and feature flags.
    var form=document.getElementById('sahdev-ai-form'),results=document.getElementById('sahdev-results');
    if(!form)return;
    form.classList.add('sdv-case-brief');
    var briefTitle=document.createElement('h3');briefTitle.textContent='Response brief';form.prepend(briefTitle);
    var tech=panel.querySelector('.sahdev-rm-tech-wrap');if(tech)tech.style.display='block';
    var toggle=panel.querySelector('.sahdev-rm-tech-toggle');if(toggle)toggle.remove();
    var rewrite=document.getElementById('btn-sahdev-rewrite');
    if(rewrite){var block=rewrite.parentElement.parentElement;block.classList.add('sdv-case-polish');pane.appendChild(block);rewrite.innerHTML='Rewrite / Polish';}
    var instruction=document.getElementById('sahdev_instruction');
    if(instruction&&instruction.tagName==='INPUT'){var area=document.createElement('textarea');Array.from(instruction.attributes).forEach(function(a){if(a.name!=='type')area.setAttribute(a.name,a.value);});area.value=instruction.value;area.rows=3;instruction.replaceWith(area);instruction=area;}
    var history=document.createElement('section');history.className='sdv-case-history';
    var context=document.createElement('section');context.className='sdv-case-context';
    pane.insertBefore(context,form);pane.insertBefore(history,context);
    var findings=document.createElement('section');findings.className='sdv-case-findings';
    el('h3','Current findings',findings);el('p','AI interpretation — review against the dated evidence before replying.',findings);
    var analysis=results&&results.querySelector('.row > .col-md-6');
    var empty=el('p','Generate an analysis to populate root cause, responsibility, risk and internal action plan.',findings);
    if(analysis){findings.appendChild(analysis);new MutationObserver(function(){empty.hidden=!!analysis.textContent.trim().replace(/ROOT CAUSE:|RESPONSIBILITY:|RISK LEVEL:|ACTION PLAN \(INTERNAL\):/gi,'').trim();}).observe(analysis,{childList:true,subtree:true,characterData:true});}
    pane.insertBefore(findings,form);
    var busy=false,lastData=null,filter='all';
    function el(tag,text,parent){var node=document.createElement(tag);if(text!==undefined)node.textContent=text;if(parent)parent.appendChild(node);return node;}
    function render(data){
        lastData=data;history.replaceChildren();context.replaceChildren();el('h3','Case timeline',history);el('h3','Current state',context);
        var button=el('button','Refresh observations',history);button.type='button';button.className='btn btn-default btn-xs';button.onclick=load;
        if(!data.enabled){el('p','Timeline collection is disabled. Enable a policy in Case Timeline & context settings.',history);return;}
        if(data.notice)el('p',data.notice,history);
        var overview=el('div',undefined,history);overview.className='sdv-case-overview';
        [['client','Latest client report'],['staff','Latest staff update'],['tool','Latest diagnostic']].forEach(function(pair){
            var latest=(data.events||[]).filter(function(e){return e.kind===pair[0];}).slice(-1)[0];
            var card=el('div',undefined,overview);el('small',pair[1],card);
            el('strong',latest?(latest.title||latest.source):'No observation',card);
            if(latest){var update=(latest.highlights||[]).slice(-2).join(' ')||latest.summary||'';el('p',update.length>220?update.slice(0,217)+'…':update,card);}
            if(latest)el('time',latest.at,card);
        });
        el('p','Highlights are selected from source text. Reported actions and offers are not independently verified.',history).className='sdv-case-reading-note';
        var filters=el('div',undefined,history);filters.className='sdv-case-filters';filters.setAttribute('aria-label','Filter case events');
        [['all','All events'],['client','Client'],['staff','Staff'],['tool','Tools'],['status','Status'],['incident','Incidents']].filter(function(pair){return pair[0]==='all'||pair[0]==='client'||pair[0]==='staff'||pair[0]==='tool'||(data.events||[]).some(function(e){return e.kind===pair[0];});}).forEach(function(pair){var b=el('button',pair[1],filters);b.type='button';b.setAttribute('aria-pressed',String(filter===pair[0]));b.onclick=function(){filter=pair[0];render(lastData);};});
        var events=(data.events||[]).filter(function(e){return filter==='all'||e.kind===filter;});
        if(!events.length)el('p','No observations match this view.',history);
        var eventList=el('div',undefined,history);eventList.className='sdv-case-event-list';eventList.tabIndex=0;eventList.setAttribute('aria-label','Case events, ordered by observation time');
        var groups={};
        if(mode==='timeline_milestones'){
            [['reported','01 · Reported'],['checked','02 · Checked'],['review','03 · Review next']].forEach(function(pair){var group=el('section',undefined,eventList);el('h4',pair[1],group);groups[pair[0]]=group;});
            el('p','Use the current findings and response brief below. A proposed reply is not a completed action.',groups.review);
            var review=el('button','Go to response brief',groups.review);review.type='button';review.onclick=function(){form.scrollIntoView({behavior:'smooth',block:'start'});instruction.focus();};
        }
        if(mode==='timeline_ledger'||mode==='timeline_map'){
            var headings=el('div',undefined,eventList);headings.className='sdv-case-column-heads';
            (mode==='timeline_map'?['Observed at','Evidence / report','Review action']:['Observed at','Source','State','Observation']).forEach(function(label){el('strong',label,headings);});
        }
        events.forEach(function(e){
            var parent=mode==='timeline_milestones'?groups[e.kind==='tool'?'checked':'reported']:eventList;
            var item=el('article',undefined,parent);item.className='sdv-case-event';item.dataset.kind=e.kind||'report';
            var time=el('time',e.at,item);time.dateTime=String(e.at||'').replace(' ','T');
            function evidenceBody(parent){
                if(data.presentation==='excerpts'&&e.excerpt)el('p',e.excerpt,parent);
                else if(e.highlights&&e.highlights.length){var list=el('ul',undefined,parent);e.highlights.forEach(function(line){el('li',line,list);});}
                else el('p',e.summary,parent);
                el('small',e.source+({tool:' · observation',status:' · ticket log',incident:' · incident record'}[e.kind]||' · reported'),parent).className='sdv-case-source';
                if(e.excerpt&&data.presentation!=='excerpts'){var detail=el('details',undefined,parent);el('summary','Read cleaned source excerpt',detail);el('p',e.excerpt,detail);}
            }
            if(mode==='timeline_map'){
                var evidence=el('div',undefined,item);el('strong',e.title||e.source,evidence);badge(e,evidence);evidenceBody(evidence);
                var action=el('button',e.kind==='tool'?'Review / recheck in Tools':'Review response brief',item);action.type='button';action.onclick=function(){if(e.kind==='tool')document.getElementById('rm-tab-tools').click();else{form.scrollIntoView({behavior:'smooth',block:'start'});instruction.focus();}};
            }else{el('strong',e.title||e.source,item);badge(e,item);var body=el('div',undefined,item);body.className='sdv-case-event-body';evidenceBody(body);}
        });
        function fields(obj,parent){Object.keys(obj||{}).forEach(function(k){var val=obj[k];if(val&&typeof val==='object'){el('h4',k.replace(/_/g,' '),parent);fields(val,parent);}else{var row=el('div',undefined,parent);row.className='sdv-case-fact';el('small',k.replace(/_/g,' '),row);el('b',String(val==null?'Unknown':val),row);}});}
        var state=data.state||[];
        if(state.length){var grid=el('div',undefined,context);grid.className='sdv-case-state';state.forEach(function(s){
            var card=el('div',undefined,grid);card.className='sdv-case-state-item';card.dataset.tone=s.tone||'unknown';card.dataset.key=s.key||'';
            var head=el('div',undefined,card);head.className='sdv-case-state-head';el('small',s.label,head);badge({badge:{tone:s.tone,label:{ok:'OK',warn:'Attention',bad:'Problem',info:'Info',neutral:'Recorded'}[s.tone]||'Unknown'}},head);
            el('b',s.value||'Unknown',card);
            if(s.details&&s.details.length){var list=el('ul',undefined,card);s.details.forEach(function(d){el('li',d,list);});}
            var meta=el('small',s.note||'',card);meta.className='sdv-case-state-note';if(s.at){var t=el('time',' · '+s.at,meta);t.dateTime=String(s.at).replace(' ','T');}
        });}
        var related=(data.context||{}).related_tickets||[];
        if(related.length){el('h4','Other open tickets',context);var rl=el('ul',undefined,context);rl.className='sdv-case-related';related.forEach(function(r){var li=el('li',undefined,rl);var a=el('a','#'+r.ticket+' '+r.subject,li);a.href='supporttickets.php?action=view&id='+encodeURIComponent(r.id);el('small',' '+r.status+' · '+r.opened,li);});}
        var recorded={};['hosting','server','domain'].forEach(function(k){if((data.context||{})[k])recorded[k]=data.context[k];});
        if(!state.length)fields(data.context,context);
        else if(Object.keys(recorded).length){var details=el('details',undefined,context);el('summary','Recorded configuration',details);fields(recorded,details);}
        el('p','Account facts describe configuration, not live availability. Compare observation times before interpreting changes.',context);
    }
    function badge(e,parent){var b=e.badge||{tone:'unknown',label:e.status||'unknown'};var node=el('span',b.label,parent);node.className='sdv-case-badge';node.dataset.tone=b.tone||'unknown';return node;}
    function failed(){history.replaceChildren();el('h3','Case timeline',history);el('p','Timeline unavailable. Existing ticket controls remain available.',history);var retry=el('button','Retry loading timeline',history);retry.type='button';retry.onclick=load;}
    function load(){if(busy)return;busy=true;history.setAttribute('aria-busy','true');var token=$('#sahdev-ai-form input[name="token"]').val()||$('input[name="token"]').first().val();
        $.ajax({url:sahdevCloudAjaxUrl,type:'POST',dataType:'json',data:{action:'get_case_timeline',ticket_id:$('#sahdev_ticket_id').val(),token:token},timeout:15000}).done(function(r){if(r&&r.status==='success'&&r.data)render(r.data);else failed();}).fail(failed).always(function(){busy=false;history.setAttribute('aria-busy','false');});
    }
    // Observe completed tool/analysis requests; no polling and no recursive refresh requests.
    $(document).ajaxComplete(function(event,xhr,settings){var data=typeof settings.data==='string'?settings.data:'';if(/action=(run_manual_tool|run_tools_for_ticket|save_response)(?:&|$)/.test(data))load();});
    el('h3','Case timeline',history);el('p','Loading dated observations…',history);load();
})();
