<?php

namespace SahdevCloud\Lib;

/**
 * What changed in each release, written for support staff (Help > What's new).
 *
 * Every release adds its entry at the top: the version must equal CloudMigrator::VERSION
 * (scratch/test_help_page.php fails otherwise). Write what staff notice, in plain words:
 * no table, file, function, server or vendor names, and nothing about how a protection works.
 * Kinds: new, improved, fixed.
 */
final class Changelog
{
    const ENTRIES = [
        ['version' => '6.10.101', 'date' => '2026-12-26', 'title' => 'The web server\'s error log gets more time to answer', 'changes' => [
            ['fixed', 'When Sahdev looks inside a customer\'s hosting account, it also asks the server for the website\'s recent error lines. On some servers that one question got no answer in time, so the error lines were missing from the result. Sahdev now asks for fewer lines, and on the staff pages (Try it on Diagnostic Tools, Site Fixes and the fix chat) it waits longer for the answer. A ticket\'s automatic look keeps its short time limit.'],
        ]],
        ['version' => '6.10.100', 'date' => '2026-12-26', 'title' => 'Autopilot looks at the picture before it checks the account', 'changes' => [
            ['fixed', 'When a ticket carried a screenshot, Autopilot\'s look into the customer\'s account could not see it. With no website named in the text, it picked one of the customer\'s websites by itself and could report an error that had nothing to do with the ticket; its staff note said it could not see the screenshot. The look now gets the same pictures as the reply, up to 3, and starts at the address or the error they show.'],
            ['improved', 'When the AI model used for the look cannot read pictures, Sahdev Cloud uses the workspace\'s "Reading pictures" model for it. With no such model, the look is told that pictures exist and does not guess what they show.'],
        ]],
        ['version' => '6.10.99', 'date' => '2026-12-26', 'title' => 'Faster looks inside a hosting account', 'changes' => [
            ['fixed', 'When Sahdev looks inside a customer\'s hosting account, it sends several reads to the server in one request to save time. On an account where one of those reads fails (for example a hosting package without a PHP version chooser), the whole answer was thrown away and every read was sent again, one by one. Sahdev now keeps the reads that did answer.'],
            ['improved', 'Try it on the Diagnostic Tools page now shows what the server said when it marks that combined request as failed, and how many reads it still returned.'],
        ]],
        ['version' => '6.10.98', 'date' => '2026-12-26', 'title' => 'A ticket with a picture is answered from the picture', 'changes' => [
            ['fixed', 'When a customer\'s newest ticket message carried a picture of an error and no website address, the AI reply was told to ask which website is affected, although the picture often shows the address or the error. The AI now reads the picture and answers from it, in reply drafts and in Autopilot. A ticket message without a picture is still asked for the address when a check needs it, and a known address is still checked as before.'],
        ]],
        ['version' => '6.10.97', 'date' => '2026-12-26', 'title' => 'A refused login on a cPanel/WHM server is not repeated every few minutes', 'changes' => [
            ['fixed', 'When a cPanel/WHM server refused the login saved for it, Sahdev sent that login again at every check. A server that counts failed logins can then block your WHMCS. Sahdev now waits 6 hours before it asks again, and asks at once when you change the login saved for that server. Test now still asks at once.'],
            ['improved', 'During the wait the server stays "Not watched" with the reason and the time of the next try. A server that stops answering still counts as down and raises its alert.'],
        ]],
        ['version' => '6.10.96', 'date' => '2026-12-26', 'title' => 'Pictures in the staff phone app', 'changes' => [
            ['new', 'With staff app 2.2.44, staff can send pictures from the phone: to the visitor in the live chat, with a ticket reply or private note, and to Copilot. Take a photo or pick up to 3 from the gallery.'],
            ['new', 'The staff app also shows the pictures attached to a ticket. Tap one to open it large.'],
            ['improved', 'Every picture from the phone gets the same checks as in WHMCS: it must be a real picture, is drawn again and made smaller. In the live chat, "Who may send a picture" set to off also hides the button in the app. If WHMCS does not keep a picture because of its allowed file types, the app says so.'],
        ]],
        ['version' => '6.10.94', 'date' => '2026-12-26', 'title' => 'Five small corrections', 'changes' => [
            ['fixed', 'On the client area AI page, two chats of the same client could answer at the same time when both were sent in the same moment. Now one of them is told to wait.'],
            ['fixed', 'A "Recent Messages Limit" of 0 or less made Sahdev send every reply of a ticket to the AI. It now counts as 1 (the ticket\'s first message only), and the Draft refine list shows the same.'],
            ['fixed', 'When you ask the customer to approve a fix and name two different live chats (one pasted in the ticket box, one chosen), Sahdev now says so. Before, the pasted one was ignored without a word.'],
            ['fixed', 'Business reports: a service whose billing cycle is written in another letter case (for example "annually") could stop the price rise view with an error. It now counts as the same cycle.'],
            ['fixed', 'Updates: when a new version fails its self-check and the previous version cannot be put back, the message now says so and names the folder that keeps the previous version. Before, it always said the previous version was put back.'],
        ]],
        ['version' => '6.10.93', 'date' => '2026-12-26', 'title' => 'Advance Business Intelligence Suite', 'changes' => [
            ['new', 'A new add-on, the Advance Business Intelligence Suite: a one-way copy of your WHMCS in a warehouse on your own server that Sahdev can study without touching WHMCS. It is separate from Business reports. The page is Workspace > Intelligence Suite and appears in the menu once your workspace has the add-on. The add-on is not on sale yet.'],
            ['new', 'Size check, free: it counts your clients, services, invoices and tickets and shows what the AI reading of your tickets would cost for the last 12 months, the last 3 years or everything. Nothing is copied and nothing is sent anywhere.'],
            ['new', 'Three ways to give the warehouse a home: Sahdev creates a database, you create one and name it, or it keeps its own tables inside the WHMCS database. The copy runs in the background, picks up changes by itself and never writes to WHMCS. Passwords, card details, keys and the text of emails are never copied.'],
            ['new', 'Dashboards: recurring revenue, money in, services started and ended, unpaid invoices by age, tickets by month, department and hour, and what tickets are about. Every figure is counted from the copy, none comes from AI.'],
            ['new', 'Tickets read by AI: one short note per ticket with the problem, the cause and the fix. Nothing is read until someone with Manage Settings approves an amount, and reading stops at that amount.'],
            ['new', 'Ask anything: type a question such as "Which 10 clients paid us the most in the last 12 months?" or "How did we fix email delivery problems?". For number questions the AI sees only the names of tables and columns, never a record, and the answer is counted on your server. "How this was worked out" shows the query.'],
            ['new', 'Content drafts: a knowledge base article, a predefined reply or a blog post, written from how your team solved tickets on a topic. Nothing is saved in WHMCS; you copy the text. What-if: a price rise, fewer services ending, more tickets, as plain arithmetic.'],
            ['new', '"Remove this client from the warehouse" for a client who asked to be forgotten, and "Remove the whole warehouse". Neither changes WHMCS.'],
        ]],
        ['version' => '6.10.91', 'date' => '2026-12-26', 'title' => 'A picture in the live chat is answered at once', 'changes' => [
            ['fixed', 'A visitor who sent a picture of an error in the website live chat with a short question, for example "my site shows this error", was first asked which website is affected, and the AI assistant looked at the picture only after a second message. A message with a picture now goes straight to the AI assistant, which reads the picture and answers. A message without a picture is still asked for the address when a check needs it.'],
        ]],
        ['version' => '6.10.89', 'date' => '2026-12-26', 'title' => 'The staff app no longer says "All clear" over a server that is not watched', 'changes' => [
            ['fixed', 'The staff app said "All clear" while Sahdev could not read one of your servers. With app 2.2.43, the incident card (widget) on the home screen of the phone turns yellow and says how many servers are not watched, and the Incidents screen says the same and points you to its Servers tab.'],
        ]],
        ['version' => '6.10.88', 'date' => '2026-12-26', 'title' => 'Pictures in the website live chat', 'changes' => [
            ['new', 'Visitors can send a picture in the website live chat: a screenshot of an error or a photo. A new "Add a picture" button sits beside the text box in every chat style; pictures can also be pasted or dropped. Up to 3 pictures go with one message. A message can be a picture alone.'],
            ['new', 'The AI assistant in the live chat reads the picture and answers from what it shows. A picture is never taken as an instruction, only as something to look at.'],
            ['new', 'Staff see the pictures in the Live Chat console and in the saved chat, and can send a picture back to the visitor with "Add a picture" under the reply box.'],
            ['new', 'A new setting on Sahdev Cloud, Live chat settings > "Who may send a picture": signed-in customers only (the start value), every visitor, or off. Off also stops staff from sending pictures.'],
            ['improved', 'Every picture is checked to be a real picture, drawn again and made smaller before anyone sees it. A visitor sees only the pictures of their own chat, and a deleted message no longer shows its picture. There is a limit per chat and per day.'],
            ['new', 'The staff phone app shows these pictures in the conversation from app version 2.2.42; tap one to open it large. Sending a picture from the phone is not there yet: use the Live Chat console.'],
        ]],
        ['version' => '6.10.87', 'date' => '2026-12-26', 'title' => 'The Sahdev badge window names a server that is not watched', 'changes' => [
            ['fixed', 'In the window of the Sahdev badge in the top bar, a server Sahdev could not read had a green dot and no word. Its row now has a yellow dot, says "Not watched" and gives the reason, as the Servers tab does.'],
            ['improved', 'In the same list, a server you switched off for monitoring now reads "Paused", the word the Incident Center uses. It read "Not watched" before.'],
        ]],
        ['version' => '6.10.85', 'date' => '2026-12-26', 'title' => 'No "All clear" while a server is not watched', 'changes' => [
            ['fixed', 'The Incident Center said "All clear. No incidents and no warnings." while a server was marked "Not watched". The headline now says how many servers are not watched, and the Overview says a problem there raises no alert and links to Servers.'],
            ['fixed', 'The Sahdev badge in the top bar and its window said "All clear" in the same case. They now turn yellow and say how many servers are not watched.'],
        ]],
        ['version' => '6.10.84', 'date' => '2026-12-26', 'title' => 'Log times in Sahdev Cloud are right', 'changes' => [
            ['fixed', 'Logs that your WHMCS sends to Sahdev Cloud carried a time without a time zone, so the portal showed them shifted by your distance from world time (5.5 hours late for India). Each time now goes out with your time zone. Logs sent before this update keep their old, shifted time.'],
        ]],
        ['version' => '6.10.83', 'date' => '2026-12-26', 'title' => 'Payment gateway warnings count real failures only', 'changes' => [
            ['fixed', 'Business > Support and Sahdev could warn that a payment gateway failed every payment while the payments went through. A payment counted as failed unless the gateway wrote one exact word for it; gateways that word a paid payment differently looked 100% failed. Payments are now read by what the gateway wrote: worked, failed, or neither.'],
            ['fixed', 'Lines in the gateway log that are no payment, such as a saved card or a subscription notice, are no longer counted as failed payments. "Attempts" in the "Payment gateways, last 30 days" table now means payments only.'],
            ['fixed', 'A payment gateway warning stayed on the page for ever. It now leaves after the next daily check that no longer finds the problem. Wrong warnings from before this update go the same way.'],
        ]],
        ['version' => '6.10.82', 'date' => '2026-12-26', 'title' => 'VPS nodes: Sahdev signs in the way WHMCS does', 'changes' => [
            ['fixed', 'A VPS node could refuse Sahdev although WHMCS manages that node with the same saved login. When Sahdev asks a VPS node for its figures, it now also signs in the way WHMCS does.'],
        ]],
        ['version' => '6.10.81', 'date' => '2026-12-26', 'title' => 'Copilot screenshots are accepted', 'changes' => [
            ['fixed', 'In 6.10.80, Ops Copilot refused every screenshot with "Only pictures can be added". Screenshots you add with the picture button, by pasting or by dropping are now accepted.'],
            ['fixed', 'On a narrow screen, the text box on the Copilot page was squeezed to a sliver beside the picture and Send buttons. The buttons now move under the text box when there is little room.'],
        ]],
        ['version' => '6.10.80', 'date' => '2026-12-26', 'title' => 'Give Copilot a screenshot', 'changes' => [
            ['new', 'Ops Copilot reads screenshots. In the Copilot window and on the Copilot page, press the picture button beside Send, paste a screenshot, or drop one on the window. Copilot reads the error or the screen and answers from it. You can send a screenshot without any text.'],
            ['new', 'Up to 3 screenshots a message and 40 a day for each staff member. PNG, JPEG, WebP and GIF pictures are taken; anything else is refused. Large pictures are made smaller before the AI gets them, which keeps the cost low.'],
            ['improved', 'A screenshot is shown only to the staff member who added it, and it is deleted when that conversation is deleted.'],
            ['improved', 'If the AI model chosen for Copilot cannot read pictures, the "Reading pictures" model from Sahdev Cloud\'s AI models page answers that message instead.'],
        ]],
        ['version' => '6.10.79', 'date' => '2026-12-26', 'title' => 'Autopilot waits for fresh scores', 'changes' => [
            ['improved', 'Autopilot decides from the mood and urgency scores of a ticket. When the customer has written again and the new message is not scored yet, Autopilot now waits for the score instead of using the old one. Until now a customer who first wrote calmly and then angrily could still get an automatic reply. In the Autopilot log such a ticket shows "waiting_analysis" until the next run.'],
            ['fixed', 'When you tested Autopilot on a ticket yourself and the test ended in "hand to staff", Autopilot ignored every later message of that customer on the ticket. A test of yours no longer takes the ticket away from Autopilot. A real hand-over still does.'],
            ['improved', 'Hosting account looks: when older lines of a web server log are left out, the note now also says the date of the newest one, marked "server time".'],
        ]],
        ['version' => '6.10.78', 'date' => '2026-12-26', 'title' => 'A refused server login is not repeated every few minutes', 'changes' => [
            ['fixed', 'When a VPS node panel refused the login saved for it, Sahdev asked again at every check. After a few refusals the panel locked itself for a while, so the lock never ended. Sahdev now waits 6 hours before it asks again, and asks at once when you change the login saved for that server. Test now still asks at once.'],
            ['improved', 'While Sahdev waits, the server stays "Not watched" with the panel\'s own message and the time of the next try. Sahdev keeps checking that the server answers.'],
        ]],
        ['version' => '6.10.77', 'date' => '2026-12-26', 'title' => 'Many small corrections', 'changes' => [
            ['fixed', 'Fix chat: when the same fix was shown in an older and a newer answer, Apply or Skip could mark the wrong card. The older copy now says "Shown again further down". A message of yours that got no answer is no longer forgotten, and after a failed step the chat no longer stays on "still working".'],
            ['fixed', 'Autopilot: on a busy helpdesk, many open tickets that Autopilot always skips could keep it from reaching a newer ticket it should answer. When sending a draft fails, the draft note is put back.'],
            ['fixed', 'Hosting account looks: when a subdomain shares the site\'s folder, the PHP version of the right site is shown and changed. When a site has two certificates, the one in use is reported. A client with more than 50 hosting accounts no longer gets "none of the accounts has this site".'],
            ['fixed', 'Site fixes: error lines that are months old no longer lead to an offer. A WordPress settings file with a commented-out database line is no longer refused. When restarting a customer\'s app fails and the app stays off, the record says so and asks for a person, instead of saying nothing changed.'],
            ['fixed', 'More kinds of passwords in a customer\'s files are hidden before the AI sees them.'],
            ['fixed', 'Domain watch: when a domain moved to another client, "Open ticket" still wrote to the old client. Expiry dates written day first (31/12/2027) were read month first, so a healthy domain could be flagged.'],
            ['fixed', 'Business: on a large WHMCS, problems past the first few thousand rows were marked as fixed although nothing had changed, which also raised "Fixed in 30 days". All rows are read now, so a check can take longer there. A group discount or a promotion code no longer shows as lost money, "Clients lost" can no longer pass 100%, and a server cost of 0 shows as 0, not "Not set".'],
            ['fixed', 'Billing trace: a credit line that only mentions a number like "#12" (an order or a ticket) is no longer taken as the refund of invoice 12.'],
            ['fixed', 'Role permissions: the page said "saved" even when saving had failed. It now shows the error.'],
            ['improved', 'Settings shared with Sahdev Cloud: one setting that is too long no longer holds back the others saved with it, and a runbook with a space in its name is no longer removed.'],
        ]],
        ['version' => '6.10.76', 'date' => '2026-12-26', 'title' => 'A VPS node that refuses Sahdev says why', 'changes' => [
            ['fixed', 'When a VPS node panel refused Sahdev\'s request, the Servers tab and Test now showed only the word "error". They now show the message the panel gave, so you can see what to correct on the node.'],
        ]],
        ['version' => '6.10.74', 'date' => '2026-12-26', 'title' => 'Ticket screenshots are read by more AI models', 'changes' => [
            ['improved', 'Screenshots and photos a customer attaches to a ticket are now read by every AI model that can read images. When the model you chose for tickets cannot, the reply comes from the model set under "Reading pictures" on the AI models page of the Sahdev Cloud portal. When no model can read them, the AI is told so and does not guess what a picture shows.'],
            ['improved', 'Ticket pictures are made smaller before the AI reads them (longest side 1280 pixels). Error messages and settings in them stay readable, and a reply with pictures costs less.'],
            ['fixed', 'A ticket with a very large screenshot could fail to get an AI reply. Large pictures are now shrunk first, and only files that really are pictures are sent.'],
            ['improved', 'Pictures a customer sends on the AI assistant page are made a little smaller too.'],
        ]],
        ['version' => '6.10.73', 'date' => '2026-12-26', 'title' => 'The Servers tab says when a server is not watched', 'changes' => [
            ['fixed', 'On the Servers tab, the card of a server that Sahdev cannot read still said "Online" and "all services and disks are fine". It now says "Not watched" and gives the reason, as the Overview already did.'],
            ['fixed', 'A server card said "all services and disks are fine" above rows marked Problem or Warning. When your rules ignore or allow those rows, or staff closed the warning, the card now says that no rule is failing and how many rows are marked.'],
            ['fixed', 'When a VPS node panel refused the saved login, the reason shown was only that it gave no answer. It now says that the panel did not accept the login and what to check.'],
        ]],
        ['version' => '6.10.72', 'date' => '2026-12-25', 'title' => 'Server problems are not missed', 'changes' => [
            ['fixed', 'A hosting server that was completely down was recorded as "login failed" and opened no incident. A server that does not answer now counts as down, and its incident opens after the minutes set in its rule.'],
            ['fixed', 'A server whose saved login no longer works looked fine, although nothing on it was being checked. It now shows "Not watched" on the Servers tab, and after 30 minutes everyone with Incident access gets one alert that says so.'],
            ['fixed', 'When a problem came back on an incident that was already recovering, or a second check failed on an open incident, nobody was alerted. Everyone with Incident access now gets an alert, on the phone too.'],
            ['fixed', 'A disk that fell from its incident limit to its warning limit (for example from 98% to 97%) was reported as "back to normal". The incident now stays open until the check is really fine.'],
            ['fixed', 'Closing a warning as Resolved or False positive also silenced the incident when the same check got worse later. Now only the warning is closed. A check that is about to open an incident can no longer be closed this way: change its rule if it is not a real problem.'],
            ['fixed', 'VPS nodes never gave their disk, memory and processor figures. They are read now, so the disk and memory rules work on them. Test now says what was read.'],
            ['fixed', 'An incident whose lead left got no more "Nobody is on it" reminders. Reminders, automatic closing and the status page also stopped when ticket-surge detection was switched off. Both work now.'],
            ['fixed', 'An incident that closed by itself while its checks were not running stayed closed although the problem was still there. It opens again at the next check. An incident that could not be saved is tried again, and a failing service that was removed from the server no longer keeps its incident open for ever.'],
            ['improved', 'Services the server itself does not monitor show as "Not watched", no longer as "down". A disk that runs out of file slots (inodes) counts as full. A server not checked for 2 hours shows "Not checked since", no longer "OK". One failed message to a phone no longer stops that phone\'s notifications.'],
        ]],
        ['version' => '6.10.71', 'date' => '2026-12-25', 'title' => 'Poll servers now works in the background', 'changes' => [
            ['improved', '"Poll servers now" in the Incident Center no longer makes the whole page wait. The button counts along ("Checking 3 of 16"), you can keep reading the page, and when all servers are checked the page shows the new result by itself. If you are writing in a form on the page at that moment, your text stays and a line asks you to reload.'],
        ]],
        ['version' => '6.10.70', 'date' => '2026-12-25', 'title' => 'Full disks are noticed', 'changes' => [
            ['fixed', 'Sahdev never saw how full a server\'s disks were, so a full disk raised no warning and no incident, although the monitoring rules for disks were in place. Disk space is now read on every check. With the standard rules, a disk at 85% full for 10 minutes gives a warning and at 95% an incident. Expect new warnings right after the update on servers whose disks are already nearly full. You find each disk under Operations & Automation > Server & Incident Watch > Servers.'],
            ['improved', 'When a server gives no disk information, Test now says so, instead of counting disks as read.'],
        ]],
        ['version' => '6.10.69', 'date' => '2026-12-25', 'title' => 'AI costs stay on your side', 'changes' => [
            ['fixed', 'On the AI assistant page, the data sent to a customer\'s browser after each message also held what their own answers had cost you. The page never showed it, but a technical person could find it. Now only the number of messages used is sent. Costs stay under Workspace > Customer AI Assistant > Usage this month.'],
        ]],
        ['version' => '6.10.68', 'date' => '2026-12-25', 'title' => 'Domain extras with their price', 'changes' => [
            ['fixed', 'When a client asks what a domain costs, Sahdev could say the price includes DNS management, email forwarding or ID protection, although your price list only says these extras are offered. Sahdev now gets the price you set for each extra and says "free" only when that price is 0.'],
        ]],
        ['version' => '6.10.67', 'date' => '2026-12-25', 'title' => 'Live chat points clients to the AI assistant', 'changes' => [
            ['improved', 'When a signed-in client asks live chat for something that needs a look inside their hosting account, such as a website error or an email problem, Sahdev now also tells them they can ask the AI assistant in their client area, with a link. It is only mentioned to clients who can use the assistant at that moment. It follows "Show the assistant to customers" under Workspace > Customer AI Assistant.'],
        ]],
        ['version' => '6.10.66', 'date' => '2026-12-25', 'title' => 'Sahdev reads your domain prices', 'changes' => [
            ['fixed', 'Sahdev could not read your domain price list, so it had no registration prices when a client asked what a domain costs. In live chat and in ticket replies it now gets the price of each domain ending in the client\'s currency, with the extras that ending offers.'],
        ]],
        ['version' => '6.10.65', 'date' => '2026-12-25', 'title' => 'Many fixes from a full code check', 'changes' => [
            ['fixed', 'Undo of a hosting change is safer. It no longer leaves an empty file when the saved copy cannot be read. The check a few minutes after a change looks at the right server, so it no longer undoes a good change. Redo stays available after a Redo that failed, and an undo that is stuck is no longer shown as finished.'],
            ['fixed', 'A client who answers "I haven\'t approved this", "nope", "cannot" or with a question is no longer read as saying yes to a change.'],
            ['fixed', 'Passwords, keys and tokens are hidden in more places: in the record of a change, in emailed replies and in what Sahdev reads from a hosting account.'],
            ['fixed', 'On the AI assistant page, a client can decline a step that failed or was refused. The later steps can then be approved, and the page says what to do.'],
            ['fixed', 'A setting that is switched off with a comment in a WordPress settings file is no longer read as the live database name, user or password.'],
            ['fixed', 'Autopilot finds its own earlier reply when the name it shows differs from its username. A draft that only failed its check can be sent from the phone notification again.'],
            ['fixed', 'In the staff app, the AI options on a ticket follow the department rules, and a very long error message no longer breaks the answer.'],
            ['fixed', 'Business reports: Profit per currency counts only the accounts billed in that currency. Credit and debit notes are left out of money received and of the payment method table. Days late stay right across a clock change. The loose payments check reads every payment. A package is no longer priced at 0 when its first product has no price.'],
            ['fixed', 'Domain watch: an old "renewal failed" is no longer reported after a later success, a valid certificate is no longer shown as expired when an old one is listed first, and expiry dates and name servers are read more reliably.'],
            ['fixed', 'Smaller fixes: month usage totals keep the whole month when history is kept for fewer days, the memory fix accepts an offer up to 4096M, text typed between angle brackets reaches the AI when you refine a draft, and "Ask the customer" in a fix chat checks that the site belongs to that client.'],
        ]],
        ['version' => '6.10.64', 'date' => '2026-12-25', 'title' => 'Sahdev sees long lists in full', 'changes' => [
            ['fixed', 'Long lists from a hosting account, such as the files in a website folder, email accounts or DNS records, could reach Sahdev cut off after about 10 entries. Several times as many now fit. If a list is still too long, Sahdev is told how many entries are missing, so it can say so.'],
        ]],
        ['version' => '6.10.63', 'date' => '2026-12-24', 'title' => 'Clients are sent to the right page for Undo', 'changes' => [
            ['fixed', 'When Sahdev tells a client that a change can be undone, it now names their own page "Changes to your hosting". Before, it could name a place only your staff can open. This covers the AI assistant page and ticket replies.'],
        ]],
        ['version' => '6.10.62', 'date' => '2026-12-24', 'title' => 'The AI assistant page stays in sync', 'changes' => [
            ['improved', 'The client\'s AI assistant page now updates by itself, like live chat. When the same chat is open in two tabs, two browsers or on a phone, messages, the answer being written, approvals, chat names and the chat list show in all of them without a refresh.'],
            ['improved', 'A change the client undoes under "Changes to your hosting" now shows as Undone in the chat too.'],
            ['fixed', 'A chat could stay on "Thinking" until the page was refreshed, although the answer was ready.'],
            ['fixed', 'A very long chat opened with its oldest messages and left out the newest ones.'],
            ['fixed', 'After a wrong PIN the client now sees why the change was not made. Before, the message disappeared at once.'],
        ]],
        ['version' => '6.10.61', 'date' => '2026-12-24', 'title' => 'A short answer when a client says thank you', 'changes' => [
            ['improved', 'When a client only says thank you and nothing is open, Sahdev answers in one or two friendly lines. It does not check the account again, and the answer does not count as an attempt. If anything is still open, the ticket gets the full look as before.'],
            ['fixed', 'Sahdev no longer tells a client that it has read-only access on tickets where it can offer changes for approval.'],
        ]],
        ['version' => '6.10.60', 'date' => '2026-12-24', 'title' => 'Fewer failed checks on hosting accounts', 'changes' => [
            ['fixed', 'Checks on a hosting account no longer fail because Sahdev filled in a field in the wrong form. Sahdev corrects it or leaves out a field the check does not have.'],
            ['improved', 'A change with a missing or wrong field is no longer offered for approval. Before, it could fail after the client had entered the PIN.'],
        ]],
        ['version' => '6.10.59', 'date' => '2026-12-24', 'title' => 'Terms, limits and handover on the AI assistant page', 'changes' => [
            ['new', 'Clients accept the AI support terms once before their first message on the AI assistant page. Who accepted, when and which version is kept. Clients who already use the page can still read their old chats, and can switch it off again at the bottom of the page. Staff who are logged in as a client cannot accept for them.'],
            ['new', 'After a number of failed changes in one chat, Sahdev stops and opens a ticket with what it found, with the status for tickets your team must take over.'],
            ['new', 'You can set the most AI credit for one chat. The chat then stops, and the client can send it to your team with one button.'],
            ['new', 'When a client asks for something that looks like misuse, the assistant does not do it. The chat is marked "Possible misuse" with the reason, and your Full Administrators are told.'],
            ['improved', 'The settings of the AI assistant page are now in the Sahdev portal too, under Live chat. A change on one side shows on the other.'],
            ['improved', 'The AI support terms now cover tickets and the AI assistant page together.'],
        ]],
        ['version' => '6.10.58', 'date' => '2026-12-24', 'title' => 'The AI assistant page follows the same rules as tickets', 'changes' => [
            ['fixed', 'PIN approvals on the client\'s AI assistant page now follow the same rules as in tickets, and a client\'s PIN typed as a chat message is hidden there too.'],
            ['fixed', 'When an account owner switches off "Let our support AI check my hosting" under Hosting Access & PIN, the AI assistant page follows it too. The assistant can still answer questions and check the website from outside.'],
        ]],
        ['version' => '6.10.57', 'date' => '2026-12-24', 'title' => 'Read-only access while Sahdev checks a hosting account', 'changes' => [
            ['improved', 'When Sahdev checks a cPanel account through an MCP connector, its access is now read-only: cPanel itself refuses any change. It gets full access only for a change that was approved, for one hour.'],
            ['improved', 'The access token in the client\'s cPanel now has your company name: "YourCompany-Sahdev-Staff-" and random characters, so clients see whose it is. cPanel can still email the client when a token is made.'],
            ['fixed', 'Expired access tokens are removed from the client\'s cPanel more reliably: when the server does not answer, Sahdev tries again.'],
        ]],
        ['version' => '6.10.54', 'date' => '2026-12-24', 'title' => 'Client PINs hidden in staff replies too', 'changes' => [
            ['fixed', 'When staff type a client\'s PIN in a ticket reply or note, it is now hidden there at once, as in client replies. PINs already in replies and notes on that ticket are hidden at the same time. Other numbers stay as they are.'],
        ]],
        ['version' => '6.10.53', 'date' => '2026-12-24', 'title' => 'Clearer tick boxes on the Autopilot page', 'changes' => [
            ['fixed', 'On the Ticket Autopilot page, boxes that are not ticked no longer look black with a dark WHMCS admin theme, and department names with "&" read correctly.'],
        ]],
        ['version' => '6.10.52', 'date' => '2026-12-24', 'title' => 'All Autopilot settings in WHMCS, and approval by link', 'changes' => [
            ['new', 'The Ticket Autopilot page in WHMCS now has the same settings as Sahdev Cloud: how Sahdev handles tickets, when it leaves a ticket to your team, "Let the client choose", the limits per ticket, and the timing. A change on one side shows on the other.'],
            ['improved', 'When Sahdev offers a fix in a ticket, the approval link comes first: the client opens it, types the PIN there and approves. Replying with the PIN still works.'],
            ['fixed', 'When a client undoes a change or makes it again, the message in the ticket now comes from that client, not from a staff member. When staff undo a change, it comes from the staff member who did it.'],
        ]],
        ['version' => '6.10.51', 'date' => '2026-12-24', 'title' => 'The client\'s switch shows in every theme', 'changes' => [
            ['fixed', 'With some client area themes, the switch that lets Sahdev work on a ticket did not show in the "Ticket Information" box. It now shows there, also in the separate box that some themes have for phones.'],
        ]],
        ['version' => '6.10.50', 'date' => '2026-12-24', 'title' => 'The client chooses whether Autopilot may answer a ticket', 'changes' => [
            ['new', 'Clients can let Sahdev work on a ticket: a box on the new ticket page, not ticked, with a link to the terms, and a switch in the "Ticket Information" box of each ticket. This is off until you turn on "Ask the client" with the Autopilot settings in the Sahdev portal, and your platform must offer it.'],
            ['new', 'When it is on, Autopilot sends its reply only in tickets the client switched on. Every other ticket stays a draft for staff. Draft Mode still stops all replies, and every change on the hosting still needs the client\'s PIN.'],
            ['new', 'Staff see on the ticket who switched it on or off, when, which terms the client accepted and how many attempts are used. Staff can switch it off at any time, and on again only when the client accepted the terms. Switching it on again after a handover lets Autopilot continue.'],
            ['new', 'Switching it off, also while Sahdev is writing, keeps the reply as a draft and withdraws an offer that waits for the client\'s approval.'],
            ['new', 'You can limit it to certain clients for a first test, set how many tickets a client may switch on per day, and link to your own terms page.'],
        ]],
        ['version' => '6.10.49', 'date' => '2026-12-24', 'title' => 'Hosting Changes fits a narrow window', 'changes' => [
            ['fixed', 'Under Workspace menu > Hosting Changes, the list no longer makes the whole page scroll sideways on a narrow window. Only the table itself scrolls.'],
        ]],
        ['version' => '6.10.48', 'date' => '2026-12-24', 'title' => 'Customer memory works again after a chat with an emoji', 'changes' => [
            ['fixed', 'One live chat with an emoji could stop the job that writes short summaries of tickets and chats, so newer conversations got none. An emoji no longer stops it, and the missing summaries are written by themselves.'],
            ['improved', 'When a single conversation cannot be saved, the others are still done and the activity log names the one that failed.'],
        ]],
        ['version' => '6.10.47', 'date' => '2026-12-24', 'title' => 'Autopilot: clear statuses, a limit per ticket and "is replying" for staff', 'changes' => [
            ['new', 'A ticket that Autopilot answered now gets the status "AI Answered", which Sahdev adds to WHMCS. It counts as active, does not wait for a reply and closes by itself like Answered. You can still choose another status on the Autopilot page.'],
            ['improved', 'A ticket that staff must handle goes to "Escalation" when your WHMCS has that status and you chose no other, else to Customer-Reply as before. This is for handovers, possible misuse and, outside Draft Mode, replies that were held back.'],
            ['new', 'While Sahdev looks into a ticket or writes, staff see the usual WHMCS notice that someone started making a reply. It goes away when Sahdev is done. When a colleague is already replying, Autopilot waits.'],
            ['improved', 'The limit per ticket now counts drafts too, and is 5 unless you set another. Tests that staff start do not count. At the limit, Autopilot stops, staff get a note with the reason and, outside Draft Mode, the client reads that the support team needs to handle it now.'],
            ['new', 'You can set the most AI credit that one ticket may use, in the Sahdev portal with the other Autopilot limits.'],
        ]],
        ['version' => '6.10.46', 'date' => '2026-12-24', 'title' => 'Autopilot keeps everything it wrote and shows staff what to check', 'changes' => [
            ['improved', 'When Autopilot writes something risky, for example "the error is fixed" or "our team will review this", nothing is removed or replaced any more. Staff get the whole reply as a draft. The private note "Check this draft before you send it" quotes each such sentence and says why to check it.'],
            ['improved', 'Such a reply is never sent by itself, also when Draft Mode is off. It waits for staff. The whole text is also kept in the Sahdev activity log.'],
        ]],
        ['version' => '6.10.45', 'date' => '2026-12-24', 'title' => 'Business reports: "Fixed in 30 days" counts real fixes only', 'changes' => [
            ['fixed', 'Business > Money to act on: "Fixed in 30 days" also counted things nobody fixed. An unpaid invoice that became older than 120 days, or a payment without an invoice older than the look-back period, left its list and was counted as fixed with its amount. Such findings now leave the list without being counted.'],
            ['fixed', 'An account on a server that moved from one heading to another, for example from "not billed" to "cancelled, still on the server", was counted as fixed under the old heading. It is now listed once, under the new heading, and not counted.'],
            ['improved', 'Findings that were counted as fixed this way before the update are checked once and taken out of the count. Real fixes, such as an invoice that was paid, stay.'],
        ]],
        ['version' => '6.10.44', 'date' => '2026-12-24', 'title' => 'Ticket Insights reads a ticket once per customer message', 'changes' => [
            ['fixed', 'Ticket Insights often read the same ticket twice within a few minutes, because an automatic "assigned to staff" message looked like something new. Each reading used credits. Now only a new customer message makes it read a ticket again. Staff replies and automatic messages no longer do.'],
        ]],
        ['version' => '6.10.43', 'date' => '2026-12-24', 'title' => 'Business reports: fewer wrong "not billed" accounts', 'changes' => [
            ['fixed', 'Business > Money to act on > Server and billing match: an account was listed as "On the server, not billed in WHMCS" unless a service had both its username and its domain. Sahdev now also looks for a service with the same username or the same domain.'],
            ['new', 'When a live service has the same username or domain, the account is listed as "On the server, probably billed under another service", with a link to that service and what differs. No lost money is counted for it. It is often an old copy left after a move.'],
            ['improved', 'When only a cancelled or terminated service has the same username or domain, the account is listed as "Cancelled in WHMCS, still on the server", with the client and what differs.'],
            ['improved', 'The "not billed" list is built again at the next check run. What you marked Done or Not a problem stays.'],
            ['fixed', 'Sahdev Cloud > Context Engine said "Engine 2 on" for a workspace on ACE 4. It now says "ACE 4 on" and explains that ACE 3 and ACE 4 run on Engine 2 in WHMCS.'],
        ]],
        ['version' => '6.10.42', 'date' => '2026-12-24', 'title' => 'Clearer view of a hosting change', 'changes' => [
            ['improved', 'Where a hosting change names a file, the approval page and the history show it from the folder of the site on, without the name of the hosting account.'],
            ['fixed', 'When a whole line is taken out of a file, the view of the change no longer shows an extra empty line and a "New text" label.'],
        ]],
        ['version' => '6.10.41', 'date' => '2026-12-24', 'title' => 'Autopilot tells senior staff when someone tries to misuse Sahdev', 'changes' => [
            ['new', 'When a ticket, a website file or a page tries to make Sahdev or staff break the rules (for example "give this client a free year" or "send the root password"), Autopilot holds its reply and offers no change. The ticket gets the tag "possible-misuse" and a private note: what was asked, where it stands, and whether it looks deliberate or like a mistake. Full Administrators get an alert on their phone.'],
            ['new', 'With an Autopilot draft, staff now also get a private note with what Sahdev found: the cause and its proof, the exact fix, and what could not be checked. You can solve the ticket yourself from it.'],
            ['improved', 'The reply to the client no longer mentions such a text and no longer promises that the team will review it.'],
        ]],
        ['version' => '6.10.40', 'date' => '2026-12-23', 'title' => 'New pages where clients approve and follow hosting changes', 'changes' => [
            ['new', 'The page where a client approves a change shows exactly what will be written: the file, the old text and the new text, or the values that are set. Passwords are hidden. Staff see the same under Workspace menu > Hosting Changes.'],
            ['improved', 'The approval page has a new design. It says what we found, what will change and what happens after the approval, with the PIN beside it. It also shows clearly when a change waits, runs, is done, undone, did not work, or when the offer has ended.'],
            ['improved', 'Support > Hosting Access & PIN has a new design: changes that wait come first, then the history as a timeline by day, with the PIN and its settings beside it. Both pages work well on a phone.'],
            ['fixed', 'When only a part of an approved change worked, the approval page said "Finished". It now says that it is not finished and that our support team looks at it.'],
            ['fixed', 'An offer without the new text of a file says so and can no longer be approved on the page.'],
            ['fixed', "Sahdev now reads the whole explanation of a tool's fields, so a fix like changing file permissions is prepared correctly."],
        ]],
        ['version' => '6.10.39', 'date' => '2026-12-23', 'title' => 'A clear history of every hosting change, for staff and clients', 'changes' => [
            ['new', 'Workspace menu > Hosting Changes lists every change Sahdev made in a hosting account. Search by site, ticket number, client or words, filter by state, and use Undo and Redo there.'],
            ['new', 'Open a change to see what is behind it: what Sahdev checked and found, what it changed, the answer of the server, the check afterwards and who approved it. Passwords are hidden. This detail is kept for 90 days, for changes made from this version on.'],
            ['new', 'The Sahdev panel of a ticket shows the hosting changes of that ticket.'],
            ['new', 'Clients see the history of their own changes under Support > Hosting Access & PIN: what was changed, when, who approved it, the result, and Undo with the time left. A change stays in the list after the 48 hours. They can also redo a change they undid, with their PIN.'],
            ['improved', 'The reply about a change ends with a link to exactly that change. It no longer explains how to undo it by hand.'],
            ['fixed', 'When staff pressed Undo under Site fixes for a change made with hosting account tools, it was treated as an undo by the client.'],
        ]],
        ['version' => '6.10.38', 'date' => '2026-12-23', 'title' => 'A file fix without the new text is refused', 'changes' => [
            ['fixed', 'If Sahdev prepared a file change without the new text, the approved change would have emptied the file. Such a change is now refused before anyone is asked to approve it.'],
        ]],
        ['version' => '6.10.37', 'date' => '2026-12-23', 'title' => 'Autopilot, Copilot and the fix chat: safer file fixes', 'changes' => [
            ['improved', 'To correct a file, Sahdev now replaces only the wrong part. The rest of the file stays as it is, also when the client changed it in the meantime. Before, it did not offer a fix for a file with an email address or a password in it.'],
            ['fixed', 'Sahdev could not find some hosting account tools, for example the one that changes file permissions, and told the client to do it by hand.'],
        ]],
        ['version' => '6.10.36', 'date' => '2026-12-23', 'title' => 'Autopilot: asks for approval only for a real fix', 'changes' => [
            ['fixed', 'When Autopilot only looked something up in the hosting account, its reply could ask the client to approve that look. Now it asks for approval only for a fix that it describes in plain words.'],
            ['improved', 'Autopilot, Copilot and the fix chat find the right hosting account tool more often, for example to correct file permissions.'],
        ]],
        ['version' => '6.10.35', 'date' => '2026-12-23', 'title' => 'Ticket Insights: no more paying twice for the same ticket', 'changes' => [
            ['fixed', 'Ticket Insights reads an open ticket once, and again only after a new reply. Before, it read every open ticket again every few hours, also when nobody had written, and each reading used AI credit.'],
            ['improved', 'The "Re-analyze interval" setting no longer has any effect, so you do not need to change it. You can still use "Re-analyze this page" on the ticket list at any time.'],
        ]],
        ['version' => '6.10.34', 'date' => '2026-12-23', 'title' => 'Autopilot: fixes the client approves with their PIN', 'changes' => [
            ['new', 'When Autopilot finds the cause inside the client\'s hosting account, it can prepare the fix and offer it in its reply. The client approves with YES and their PIN in the ticket, or on the approval page. Then Autopilot makes the change, checks the result and tells the client. This is off until you choose who may approve "A fix Autopilot found" under Site fixes, "Who may make each change".'],
            ['new', 'The manual Autopilot test can send its reply to the client for one ticket, also while Draft Mode is on.'],
            ['improved', 'A PIN in a ticket reply approves a change only together with a clear yes. A PIN alone, or a yes with a condition, changes nothing, and the client is told how to approve.'],
        ]],
        ['version' => '6.10.33', 'date' => '2026-12-23', 'title' => 'Business: client names with "&" read correctly', 'changes' => [
            ['fixed', 'Client and company names that contain "&" or a quote showed as "&amp;" in the Business lists and reports. They now read as you typed them in WHMCS.'],
        ]],
        ['version' => '6.10.32', 'date' => '2026-12-23', 'title' => 'Autopilot: waiting tickets go on, better account checks', 'changes' => [
            ['fixed', 'Autopilot now answers waiting tickets on every scheduled run. Before, a ticket it had paused on, or left for the next run, could wait for hours when no other ticket had news.'],
            ['improved', 'Sahdev finds the right check in a hosting account more often, also when it searches with a long question. This helps it look at the page or file the client wrote about.'],
        ]],
        ['version' => '6.10.31', 'date' => '2026-12-23', 'title' => 'Business: fewer false alarms in "Money to act on"', 'changes' => [
            ['fixed', '"On the server, not billed in WHMCS" no longer lists an account twice when WHMCS has two server entries for the same machine, and no longer lists an account that is billed under the other entry. A reseller under one entry now covers their accounts under both.'],
            ['fixed', 'An account whose service was cancelled or terminated in WHMCS, also under another server entry, now shows as "Cancelled in WHMCS, still on the server", with the client and the service to open.'],
            ['fixed', 'The credit note check was renamed "Credited more than the invoice total". It no longer flags an invoice that has several credit notes of the same amount when together they do not exceed the invoice. It flags only invoices where more was taken off than the invoice was worth.'],
            ['fixed', '"Same payment recorded more than once" leaves out a payment that a refund or a debit note already took back.'],
            ['improved', 'After this update the four checks above start clean: their old open findings are removed once and the next check run finds the true ones again. Findings you marked "Done" or "Not a problem" stay.'],
            ['fixed', 'Overdue invoices: an invoice that is still marked Unpaid but has nothing left to pay is no longer counted or listed.'],
            ['fixed', 'The "Money in" chart stops at today for the current month, like the number above it. A payment dated in the future no longer makes the two differ.'],
            ['fixed', 'Support quality: department names with "&" read correctly, and "First reply per week" is shown in minutes when your team answers within the hour.'],
            ['fixed', 'The morning brief no longer shows a piece of code instead of a sentence with some AI models.'],
        ]],
        ['version' => '6.10.30', 'date' => '2026-12-23', 'title' => 'Business: ask a question, support quality, goals and the staff app', 'changes' => [
            ['new', 'Business has a new Ask tab (paid add-on "Business reports"). Type a question in your own words, such as "Which clients cost me more than they pay?". Sahdev picks the report that answers it and shows a short answer on top of that report. Every figure comes from your WHMCS; the AI only words the answer.'],
            ['new', 'The "Support and Sahdev" tab has two more views with the add-on. Support quality shows how long clients wait for a first reply, how many tickets have no reply yet, how many are solved with one reply and how clients rate replies, for the whole team and per department. No staff member is named.'],
            ['new', 'Sahdev\'s value shows the staff time Sahdev saved each month next to what its AI cost you.'],
            ['new', 'A new "Goals and notes" screen at the top of the Business page: set a target for recurring revenue, money in or paying clients, and the Overview shows how far you are. Add a note to a day, such as a price change, and the charts mark that day. Incidents are marked by themselves.'],
            ['new', 'The staff app has a Business screen with the same reports, lists and Ask (app 2.2.41 and later).'],
            ['new', 'The morning brief can come to the staff app as a notification. Switch it on in the Business settings.'],
            ['new', 'Copilot can read a Business report when you ask it about revenue, clients, renewals, profit or support, if you have the right to view Business reports.'],
            ['improved', 'The Business settings have two new values: how many questions a day Ask may answer, and the brief notification.'],
        ]],
        ['version' => '6.10.29', 'date' => '2026-12-23', 'title' => 'Business: profit, pricing and income', 'changes' => [
            ['new', 'Business has three new tabs (paid add-on "Business reports"). Profit shows what each client, product and server leaves you after server, licence, domain, payment and support costs, and lists the clients who cost you more than they pay.'],
            ['new', 'A new Costs screen, opened at the top of the Business page, is where you enter what your servers, licences and domains cost. A server starts with the Monthly Cost you already set in WHMCS. Costs are entered in WHMCS only and stay there.'],
            ['new', 'Pricing shows the prices in other currencies that drifted from your main price as the exchange rate moved, what a price rise would bring and when each client reaches it, a "what if" test with clients leaving and costs changing, and what each promo code really brought. Nothing is changed in WHMCS from this tab.'],
            ['new', 'The price rise plan can draft the notice to your clients with AI. You read it, change it and send it yourself.'],
            ['new', 'Income shows what you earned each month next to the money that came in, how much clients have paid for that you have not delivered yet, and how much of your income hangs on one client, payment method, country or server.'],
            ['improved', 'The Business settings have three new values: what an hour of support costs you, how many minutes a staff reply takes, and from which gap a price is listed.'],
        ]],
        ['version' => '6.10.28', 'date' => '2026-12-23', 'title' => 'See what Autopilot looked at before it wrote', 'changes' => [
            ['new', 'For every Autopilot reply that looks into the ticket first, the debug log now keeps what it checked, how long that took and what the reply was written from. Passwords and keys are masked.'],
        ]],
        ['version' => '6.10.27', 'date' => '2026-12-23', 'title' => 'Autopilot leaves merged and old tickets alone, and waits less', 'changes' => [
            ['fixed', 'Autopilot could pick up a ticket that was merged into another one long ago, because WHMCS keeps its old status. Merged tickets are now left out, also from the ticket analysis.'],
            ['fixed', 'When a WHMCS escalation rule moved a ticket to another status while Autopilot was waiting or writing, Autopilot threw its reply away. It now carries on. When a colleague moves the ticket, it still steps back.'],
            ['fixed', 'Website and DNS checks could take almost a minute and then fail for some domains. They now use a faster way to look up a domain.'],
            ['improved', 'Autopilot answers tickets of the last 7 days only. Older open tickets stay with your team, so switching Autopilot on or adding a status never starts replies to old tickets.'],
        ]],
        ['version' => '6.10.26', 'date' => '2026-12-23', 'title' => 'Business: clients at risk, renewals and a morning brief', 'changes' => [
            ['new', 'Business has a new tab, Clients to act on (paid add-on "Business reports"). Every night Sahdev lists the clients who may leave and shows each warning sign: an unpaid invoice, a cancellation request, many tickets in a month, a suspended service, a downgrade. It also lists yearly renewals that are coming up, former clients worth a message, and upgrade chances such as a service close to its limit or a client who keeps only domains with you.'],
            ['new', 'A yearly renewal on that list says later what became of it: renewed and how much was kept, or not renewed and how much was lost.'],
            ['new', 'Two new reports. Renewals shows what falls due in the next 30, 60 and 90 days and how much of it your clients usually pay. Why clients leave sorts every cancellation by its reason and shows the monthly amount lost to each one.'],
            ['new', 'Today is a short morning brief: what changed, what is at risk and what to do first. It can also be emailed once a day; switch that on under Settings on the Business page.'],
            ['new', '"Draft a message" on a client finding writes a message you can change and copy into your own email or ticket. Sahdev sends nothing. If the text holds a figure that was not in the finding, the page tells you to check it first.'],
            ['improved', 'AI only words the brief, sorts the reasons clients wrote and drafts messages. Every number comes from your WHMCS. Client names, email addresses and domains are hidden from AI unless you allow them under Settings on the Business page. You can also switch AI off there: the reports then show plain lists.'],
            ['improved', 'The Sahdev Cloud portal shows the same new tabs under Business. Sahdev changes nothing in your WHMCS from these reports: every row links to the page where you act.'],
        ]],
        ['version' => '6.10.25', 'date' => '2026-12-23', 'title' => 'Autopilot understands your own ticket statuses', 'changes' => [
            ['new', 'Autopilot now reads from your WHMCS which statuses mean "this ticket waits for us": every status you show under Awaiting Reply and every status your escalation rules move waiting tickets to. It works with any names, and a status or rule you add later counts by itself. You can still make an exception under Autopilot.'],
            ['improved', 'When a colleague moves a ticket to such a status by hand, Autopilot leaves the ticket to them. The log says so.'],
        ]],
        ['version' => '6.10.24', 'date' => '2026-12-23', 'title' => 'Business: right numbers in every currency, and money to act on', 'changes' => [
            ['new', 'Workspace > Business replaces Organization Intelligence. Recurring revenue now counts services, addons and domains, and each currency is turned into your main one at the rate of its own day. A moved exchange rate no longer looks like growth or loss.'],
            ['new', 'Look at the same numbers in three ways: at actual rates, at one fixed rate, or each currency by itself. Press "Why?" on a number to see what changed it: new clients, upgrades, downgrades, lost clients, and the exchange rate as a step of its own. History starts on the day you update, and trends fill in day by day.'],
            ['new', 'Money to act on (paid add-on "Business reports"): every night Sahdev compares your servers with your billing and checks your invoices. It lists hosting accounts you run but do not bill, accounts still live after a cancellation, invoices marked Paid with money missing, payments recorded twice, services nobody invoices, clients on an old low price and overdue invoices nobody followed up. Each has the amount, the reason and one next step. You mark it Done or Not a problem; Sahdev changes nothing in WHMCS by itself.'],
            ['new', 'The same page is in the Sahdev Cloud portal under Business. The numbers stay in your WHMCS: the portal reads them live and keeps none.'],
            ['improved', 'Charts are drawn by Sahdev itself in the White, Dark and Black themes, with a table behind each chart. The page no longer loads a chart script from another site.'],
            ['fixed', 'The old page added all currencies together as dollars, counted only hosting as recurring revenue, compared a part month with a full one and guessed the first reply time from 50 tickets. All four are corrected, and Copilot\'s financial figures use the corrected recurring revenue.'],
        ]],
        ['version' => '6.10.23', 'date' => '2026-12-23', 'title' => 'Autopilot looks first and checks its reply', 'changes' => [
            ['new', 'Autopilot can look into a ticket before it answers: the customer\'s services, their websites and hosting account, and your plans and prices in the customer\'s own currency. It only looks and never changes anything. Switch it on under Autopilot with "Look first, then check the reply". It is off until you do, and each reply then uses more AI credits.'],
            ['new', 'With the same switch, a second check reads every finished reply. A reply that leaves a question open, or says something without proof, is not sent. Your team gets it as a draft, with the reasons in a note.'],
            ['new', 'You can choose more ticket statuses for Autopilot to answer. This helps when a WHMCS rule moves new tickets to a status of your own.'],
            ['fixed', 'The Autopilot log now says when a waiting ticket was moved to a status Autopilot does not answer. Before, the ticket was left out without a word.'],
            ['fixed', 'An automatic WHMCS message no longer starts Autopilot\'s waiting time again, and Autopilot leaves a ticket alone when a colleague wrote last.'],
            ['improved', 'The Autopilot log gives its reasons in plain words and lists the same reason once per message.'],
        ]],
        ['version' => '6.10.22', 'date' => '2026-12-22', 'title' => 'Client pictures in Client memory', 'changes' => [
            ['new', 'Client memory shows the client\'s Gravatar picture, on their page and in the list of all clients. Without a Gravatar you see their initials, as before.'],
            ['improved', 'A long "How to answer this client" list shows the latest six lines first, with a button for the rest.'],
            ['fixed', 'With more than five overdue invoices, the notice at the top now also links to the others.'],
        ]],
        ['version' => '6.10.21', 'date' => '2026-12-22', 'title' => 'A new page for each client', 'changes' => [
            ['new', 'The Client memory page of a client is redesigned. It opens with the name, company and what needs attention, then how to answer this client, the mood as a line you can click, payments, all products and services with addons, and all domains.'],
            ['new', 'Tickets and chats have a section of their own, with a one-sentence summary, the mood and what Sahdev learned from each. You can filter and search them.'],
            ['new', 'Press Trace on anything Sahdev knows to see when and where it was learned, what it said before and what else came from the same ticket or chat.'],
            ['improved', 'Tickets, chats, products, domains, invoices and the client open in a new window when you click them.'],
            ['fixed', '"How they like to be answered" listed what tickets were about. It is now "How to answer this client" and holds real instructions for the next reply. Press Ask Sahdev to profile once on a client to replace the old lines and to get summaries of earlier tickets and chats.'],
        ]],
        ['version' => '6.10.20', 'date' => '2026-12-22', 'title' => 'Faster profiles for clients with a long history', 'changes' => [
            ['improved', 'Ask Sahdev to profile reads much more at once: up to 100 tickets and chats in one AI request, before 40. A client with years of history needs fewer requests and is ready sooner, and Sahdev can learn more from each one.'],
            ['improved', 'When the AI cannot manage a large part, Sahdev reads the rest of that client in smaller parts by itself.'],
            ['fixed', 'Custom fields marked "Admin Only" in WHMCS are no longer given to the AI with a ticket. Fields the client can see still are, if custom fields are switched on in Settings.'],
        ]],
        ['version' => '6.10.19', 'date' => '2026-12-22', 'title' => 'Copilot traces billing and searches the activity log', 'changes' => [
            ['new', 'Ask Copilot to "trace billing" for a client or an invoice. It puts invoices, payments, refunds, client credit, credit notes and debit notes on one timeline and lists what does not add up: missing or repeated payments, invoices paid but still open, money on the wrong invoice or client, and credit that does not match its history. Each line says where to fix it. It only reads; it never changes anything.'],
            ['new', 'Ask Copilot who did what in WHMCS: it can search the activity log by client, staff member, text and dates. Passwords and keys in the log are hidden.'],
            ['new', 'Copilot can also list payments, refunds and invoice lines. All of this is off until an administrator allows it for a role under Copilot Database Access.'],
        ]],
        ['version' => '6.10.18', 'date' => '2026-12-22', 'title' => 'Client memory opens again', 'changes' => [
            ['fixed', 'Client memory showed "Missing Ticket ID." instead of the client. It opens now, on its own page, on the client\'s Summary page and beside a ticket, and its buttons work.'],
        ]],
        ['version' => '6.10.16', 'date' => '2026-12-22', 'title' => 'Sahdev remembers each client', 'changes' => [
            ['new', 'Client memory: after each ticket and live chat Sahdev adds what it learned about the client, such as how they like to be answered, what they run, who else writes for them and what was promised. Every item has a date and a link to where it came from. It starts when you choose AI Context Engine 4 in the Sahdev Cloud portal.'],
            ['new', 'A client who chatted about a problem and then opens a ticket, or the other way round, is not asked everything again: Sahdev carries on from where it stopped, also when they only say "hi".'],
            ['new', 'See it on the client\'s Summary page, beside a ticket under "What Sahdev remembers", and under Workspace > Client memory, with the client\'s mood, payments, products and a timeline. You can add notes, correct or remove items, pause learning, export, or make Sahdev forget the client.'],
            ['new', 'Mood, money, client type, habits and staff-only notes are for staff. They are not given to the AI that answers clients.'],
            ['new', 'A new permission, "Client Memory", decides which admin roles see it. Full administrators have it from the start.'],
            ['new', 'Ask Sahdev to profile: on a client\'s memory, one button lets Sahdev read all their old tickets, live chats, assistant chats and staff notes, oldest first, and fill the memory. It first tells you how many conversations and about how many AI requests that takes. You can stop it and go on later.'],
            ['new', 'On Workspace > Client memory you can tick several clients and have them all profiled, one after the other. It goes on in the background when you leave the page.'],
            ['new', 'What Sahdev learns from staff notes and payments is marked "Staff only" and is not given to the AI that answers clients.'],
            ['new', 'Chats with the customer AI assistant now teach the client memory too, 10 minutes after they go quiet. This is one small AI request for each chat.'],
            ['new', 'Ops Copilot can look up what Sahdev remembers about a client, for roles with the "Client Memory" permission.'],
        ]],
        ['version' => '6.10.15', 'date' => '2026-12-18', 'title' => 'Better answers to buying questions in live chat', 'changes' => [
            ['fixed', 'A visitor asking which plan to buy, for example a website with their own domain and business email, now gets a real answer about plans and prices. Before, the chat asked "Which website, domain, email domain or hosting service is affected?" as if something were broken.'],
            ['improved', 'A visitor who is suspended, or whose chat is paused for unwanted messages, now reads: "Kindly raise a support ticket. Your AI chat limit has been exceeded or this chat was flagged. Please create a support ticket or contact a human agent through our official channels."'],
        ]],
        ['version' => '6.10.14', 'date' => '2026-12-17', 'title' => 'Ban or suspend a live chat visitor', 'changes' => [
            ['new', 'In the Live Console, the "Ban visitor" list above a chat suspends the visitor for 1 hour, 1 day or 7 days, or bans them for good. They can no longer chat from that browser, network address or client account, and the chat closes. Pick "Lift the ban" in the same list to undo it.'],
            ['new', 'The staff app has the same choices behind the block button at the top of a chat (app 2.2.39).'],
            ['fixed', 'The visitor details in the Live Console show the visitor\'s own network address instead of yours.'],
        ]],
        ['version' => '6.10.13', 'date' => '2026-12-17', 'title' => 'Set your own live chat speed limits and spam guard', 'changes' => [
            ['new', 'Choose how many messages a minute one chat and one network may send, and how the spam guard reacts: how many warnings before the AI pauses or the chat pauses, and for how long. Find them in the Sahdev Cloud portal under Live Support > Access & limits, "Spam guard & message speed". Your platform sets the highest values you can pick.'],
            ['new', 'Add your own words for the spam guard to treat as insults, or switch the spam guard off.'],
        ]],
        ['version' => '6.10.12', 'date' => '2026-12-17', 'title' => 'Live chat that stops spam and lets real customers keep talking', 'changes' => [
            ['improved', 'Customers can send far more messages before the live chat asks them to slow down or open a ticket. Guests get 30 messages a day instead of 5, signed-in clients 100 instead of 30, and one chat can run three times longer.'],
            ['improved', 'Many visitors on the same office or mobile network can chat at the same time without being held up by each other.'],
            ['new', 'The live chat spots nonsense, the same message sent again and again, and insults. It answers with a short warning instead of an AI reply, so no AI credit is used. After a few warnings the AI pauses in that chat for half an hour (your team can still reply), and a visitor who keeps going is paused for a few hours.'],
        ]],
        ['version' => '6.10.11', 'date' => '2026-12-16', 'title' => 'Faster live chat replies', 'changes' => [
            ['improved', 'Visitors see a team member\'s reply in about a second and a half while a chat is busy, instead of up to four seconds. Quiet chats and chats in a background tab check less often, so your server does less work.'],
            ['improved', 'When a visitor comes back to a tab with the chat open, new replies show at once.'],
        ]],
        ['version' => '6.10.10', 'date' => '2026-12-16', 'title' => 'Chat aliases, staff photos, past chats and help links', 'changes' => [
            ['new', 'Join a live chat under an alias. Under My Preferences > Live chat profile, add up to 10 aliases, each with an optional picture (an https address or a Gravatar email), and pick the name you join chats as. Visitors see only the alias: never your real name or email. Your team still sees who sent each reply, as "Alias (your name)".'],
            ['new', 'Choose the photo visitors see beside your replies: your initials, your Gravatar or a picture address. The page shows a live preview of the visitor\'s chat.'],
            ['new', 'The Live Console has a "Join as" list when you have aliases, and shows which name the visitor sees in each chat.'],
            ['improved', 'When a staff member joins, the chat header shows their name and photo. When the chat goes back to the AI, the header shows your AI\'s name again.'],
            ['new', 'Visitors can open their past chats: guests on the same browser, signed-in clients from any device. A chat that ended opens read-only, with Download and Start new chat buttons.'],
            ['new', 'Add Help & links buttons (FAQ, help pages, any link) in the live chat settings in Sahdev Cloud. Every chat style shows them, and WhatsApp, in the ⋯ menu; the Home screen style also lists them on its start screen.'],
            ['improved', 'Turning alert sounds off in the Live Console now stays off after a reload, and live chat alerts on other admin pages have a Mute alerts button.'],
            ['fixed', 'Sounds stayed off for staff whose sound choice was never saved. They are now on until a staff member turns them off.'],
            ['fixed', 'A chat title or message in the past chats list could break the list. All of it now shows as plain text.'],
        ]],
        ['version' => '6.10.9', 'date' => '2026-12-16', 'title' => 'Telegram and Discord bots', 'changes' => [
            ['new', 'Your clients can chat with you on Telegram and Discord. The AI answers as in the live chat, and the chats appear in the Live Console, so your team can take over and reply from WHMCS, the staff app or Sahdev Cloud.'],
            ['new', 'A client who links their account can open tickets, see their open tickets and answer them from the bot, and gets your ticket replies there. They take a one-time code on a page of your client area (its address is on the bots page; a code works once, for 15 minutes) and send it to the bot. They can unlink any time on the same page.'],
            ['new', 'A staff bot can send your team new tickets, client replies and live chat alerts, and staff can answer tickets and chats from it.'],
            ['new', 'Sahdev Cloud > Telegram & Discord bots shows the status and how many client accounts are linked. The bots themselves are set up in Sahdev Cloud.'],
        ]],
        ['version' => '6.10.8', 'date' => '2026-12-15', 'title' => 'Your AI is called by the name you gave it', 'changes' => [
            ['fixed', 'The live chat showed "Sahdev AI" above every AI answer, while the AI introduced itself by the name you gave it in Sahdev Cloud. Answers now show that name, older answers included.'],
            ['fixed', 'Messages your clients get about hosting changes (asking for the PIN, the change made, the change undone) and tickets opened from a live chat now use your AI\'s name instead of "Sahdev".'],
            ['improved', 'Staff see the same name in the fix chat, the staff app, the chat history and on the Copilot button, which now reads "Open" followed by that name.'],
        ]],
        ['version' => '6.10.7', 'date' => '2026-12-15', 'title' => 'Sell Sahdev Chat to your clients', 'changes' => [
            ['new', 'Sell Sahdev Chat to your clients from WHMCS. Each client gets their own Sahdev Chat workspace, made when their order is set up and suspended, unsuspended or closed with the service. Their AI use is paid from your Sahdev balance, up to a monthly cap you set on the product, and you choose the price.'],
            ['new', 'Your clients open their workspace with the Open Sahdev Chat button on their service page, without a password, and see how much of this month\'s cap they used. Staff see the workspace and its use on the service in the admin area.'],
            ['new', 'To start, ask Sahdev to allow reselling, make a key in the portal under Sahdev Chat > Reselling, and add it as a Sahdev Chat server in WHMCS. Closing a service erases that client\'s chats for good.'],
        ]],
        ['version' => '6.10.6', 'date' => '2026-12-15', 'title' => 'AI chats link your Terms of Service and Privacy Policy', 'changes' => [
            ['new', 'Under the customer AI assistant and in the live chat notice, customers now read "By chatting here you agree to our Terms of Service and Privacy Policy", with links to both.'],
            ['new', 'Set both addresses in the Customer AI Assistant settings. If the Terms address is empty, the one set in WHMCS is used; a link without an address is left out.'],
        ]],
        ['version' => '6.10.5', 'date' => '2026-12-15', 'title' => 'Customer AI assistant: screenshots', 'changes' => [
            ['new', 'Customers can add screenshots to the AI assistant with the + button, by pasting or by dropping them in. The assistant looks at them with the message (with models that can see pictures).'],
            ['new', 'Only pictures are taken (PNG, JPEG, WebP or GIF): at most 3 per message and 4 MB each. Every picture is checked and drawn again, so nothing else hidden in the file is kept. Pictures are kept privately, shown only to the customer and to staff in the chat, and deleted with the chat.'],
            ['new', 'Settings: choose how many pictures one customer may add a day, or set 0 to turn pictures off.'],
        ]],
        ['version' => '6.10.4', 'date' => '2026-12-15', 'title' => 'Customer AI assistant: remembers long chats and projects', 'changes' => [
            ['improved', 'In long chats the customer AI assistant now keeps a short summary of the earlier messages and reads it with the newest ones, so answers stay on track and cost less.'],
            ['improved', 'Summaries of chats that went quiet are made later at a lower price, so they are ready when the customer comes back.'],
            ['new', 'In a project, the assistant can save short facts it learned (for example where the shop is installed) and uses them in every later chat of that project. Customers see these notes on the project page and can delete any of them. Passwords and keys are never saved.'],
        ]],
        ['version' => '6.10.3', 'date' => '2026-12-15', 'title' => 'Customer AI assistant: answers appear as they are written', 'changes' => [
            ['improved', 'The customer AI assistant\'s answer now appears word by word while it is written (with Claude models), instead of all at once at the end.'],
            ['improved', 'Sending a message returns at once and the assistant works in the background, so a slow answer never breaks on servers that stop long page requests. If an answer could not start or stopped half-way, WHMCS answers it by itself a few minutes later.'],
            ['improved', 'The page checks for progress more often while the assistant works.'],
        ]],
        ['version' => '6.10.2', 'date' => '2026-12-15', 'title' => 'Customer AI assistant: faster first answers', 'changes' => [
            ['improved', 'Before it starts, the customer AI assistant takes a quick look at the chat\'s hosting account: does the site load, its DNS, PHP version, disk space and the last error lines. Many questions are answered in one step instead of several. The look is kept 5 minutes at most, because a site or DNS change can take a moment to show, and the assistant checks again when it needs to.'],
            ['improved', 'The assistant now has ready-made tools for the usual jobs (error log, files, PHP version, email accounts, DNS records, SSL, disk space, databases, writing a file, changing the PHP version), offered only when the account\'s server has them. It no longer has to search for a tool first.'],
            ['improved', 'When the assistant reads several things at once, they now run at the same time, so answers come faster.'],
        ]],
        ['version' => '6.10.1', 'date' => '2026-12-15', 'title' => 'Customer AI assistant: cost limits, memory, incidents and a readable hand-over', 'changes' => [
            ['improved', 'Answers from the customer AI assistant cost less: the parts of each request that stay the same are now read from the AI\'s prompt cache, and Sahdev Cloud charges cached reading at a tenth of the normal price.'],
            ['new', 'Customer AI Assistant > Limits has a cost a day and a cost a month per customer (in USD). When a customer reaches it, they see that today\'s or this month\'s allowance is used, never an amount. Usage this month shows each customer\'s cost and how much came from the cache.'],
            ['new', 'With Context Engine 2 on, the assistant knows what was said in the customer\'s earlier tickets and live chats.'],
            ['new', 'When a status page incident affects the customer\'s server, the assistant page shows it at the top, and the assistant mentions it first when the customer\'s problem may come from it.'],
            ['improved', 'Ask a person now opens a ticket that starts with a short summary (what the customer needs, the service, what was checked, changes made, what is still open), followed by the chat in easy-to-read form with each step\'s state. A staff-only note links to the full chat in WHMCS.'],
        ]],
        ['version' => '6.10.0', 'date' => '2026-12-15', 'title' => 'Customer AI assistant: server details, clean text, tidy lists', 'changes' => [
            ['improved', 'The customer AI assistant now simply follows MCP connectors: every server that is on there can be used, and a server turned off there is out of reach at once. Its own server list is gone, so a newly added server no longer needs ticking in two places. The sidebar says "Can look inside" for a server in Safe mode.'],
            ['fixed', 'An apostrophe or quote in a customer\'s message showed up as code (server&#039;s) to the assistant and on the page. Messages, chat names and projects now keep exactly what the customer typed; earlier chats are repaired once.'],
            ['improved', 'The assistant now knows each hosting service\'s server, its IP address (the dedicated IP when there is one) and nameservers, as shown on the client area service page, so it can answer "what is my server IP?" right away. Passwords are never shared with it.'],
            ['fixed', 'Numbered steps with sub-points in an answer (for example Type, Name, Value under one step) now stay numbered 1, 2, 3 instead of counting the sub-points as steps.'],
        ]],
        ['version' => '6.9.99', 'date' => '2026-12-15', 'title' => 'MCP connectors page: switches look right in every admin theme', 'changes' => [
            ['fixed', 'On the MCP connectors page, the on/off switches showed as plain tick boxes in the WHMCS admin theme. They are switches now.'],
            ['fixed', 'The Save button on that page sits on the left, so the Sahdev button in the corner no longer covers it.'],
        ]],
        ['version' => '6.9.98', 'date' => '2026-12-15', 'title' => 'A simpler MCP connectors page', 'changes' => [
            ['improved', 'The MCP connectors page uses on/off switches, and one short row per server: on or off, "Looks only" or "May change", and its block template. Staff roles open only when you click "Staff", and "All on" and "All off" set every server at once.'],
            ['improved', 'Block templates are folded away under their own heading, and the Save button stays in view while you scroll.'],
            ['fixed', 'A block template name with "&" no longer turns into "&amp;amp;" after each save.'],
        ]],
        ['version' => '6.9.97', 'date' => '2026-12-15', 'title' => 'Customer AI assistant: right DNS answers, and every MCP server in one tick', 'changes' => [
            ['fixed', 'The customer AI assistant could say a domain has "no A record" when only the WHMCS server\'s own DNS lookup failed. It now asks public DNS too, and a lookup that did not answer is never called a missing record.'],
            ['new', 'Customer AI Assistant > Servers it may work on has "Every server that is on in MCP connectors", so servers you turn on later are included. The page now says that this list is separate from the staff list in MCP connectors.'],
            ['improved', 'The assistant now writes dates, amounts and ticket numbers only from what it read in the chat, and no longer says it opened a ticket or changed billing: customers use Ask a person for that.'],
        ]],
        ['version' => '6.9.96', 'date' => '2026-12-15', 'title' => 'The customer AI assistant fills the screen', 'changes' => [
            ['fixed', 'The customer AI assistant page is now as tall as the window. It was measured before the client area theme finished loading and came out too short.'],
            ['improved', 'The page title and breadcrumb above the assistant are hidden; the assistant shows its own name.'],
            ['fixed', 'The live chat widget no longer appears on the assistant page, where its bar covered the message box.'],
        ]],
        ['version' => '6.9.95', 'date' => '2026-12-15', 'title' => 'A wider customer AI assistant, and its chats on the client profile', 'changes' => [
            ['improved', 'The customer AI assistant now uses the whole width of the client area and the height of the window, so long answers, code and steps have room. The client area side menus are hidden on that page only.'],
            ['new', 'A client\'s profile in WHMCS (Summary) lists their AI assistant chats, deleted ones too, with a link to each conversation and to all of them.'],
            ['improved', 'Staff who manage live chat can now read the customers\' assistant chats and usage. Changing the assistant\'s settings still needs the right to change Sahdev settings.'],
            ['improved', 'The chats list shows each chat\'s project, and a conversation shows its project and hosting service.'],
        ]],
        ['version' => '6.9.94', 'date' => '2026-12-15', 'title' => 'An AI assistant for your customers in the client area', 'changes' => [
            ['new', 'Your customers can chat with your own AI assistant in the client area (menu Support > AI Assistant). It answers questions about their services, domains, invoices and tickets, checks their websites, finds errors and writes code and website pages.'],
            ['new', 'Chats are kept in WHMCS. Customers start new chats, rename, archive and delete them, and see their earlier chats. Staff read every chat, deleted ones too, under Workspace > Customer AI Assistant > Chats.'],
            ['new', 'You decide what the assistant may do on a customer\'s hosting: nothing (it only explains), look only, or changes the customer approves one by one with their PIN. Approved changes appear under Changes to your hosting and can be undone for 48 hours.'],
            ['new', 'You choose who gets the assistant (every client, clients with an active service, or clients with chosen products), which servers it may work on through MCP connectors, tools it may never use, and how many messages and changes each customer may use per day and month.'],
            ['new', 'The sidebar lists the customer\'s hosting accounts: one click picks the account the assistant works on, and each shows whether the assistant can look inside it.'],
            ['new', 'Customers make projects (a site, a shop, a move) with their own instructions and hosting account, and sort them into groups. Chats started in a project follow its instructions; chats can be pinned and moved between projects.'],
            ['new', 'Its name, welcome line, colour, starter questions, the note under the message box and your own instructions are yours to set. When a customer wants a person, one click opens a ticket with the chat in it.'],
            ['improved', 'Turn it on in Workspace > Customer AI Assistant. It is off until you do. Each answer uses your Sahdev Cloud AI credits.'],
        ]],
        ['version' => '6.9.93', 'date' => '2026-12-15', 'title' => 'Fix chat steps stop when an earlier step did not work', 'changes' => [
            ['fixed', 'In the fix chat, a step that did not work now shows "Not applied" instead of "Applied".'],
            ['improved', 'When a step did not work, the steps after it wait, because they may depend on it (for example a backup before an overwrite). Skip the step that did not work to go on without it.'],
            ['fixed', 'The fix chat no longer shows the same step twice in one answer.'],
            ['improved', 'The fix chat leaves it to each step to show whether it can be undone, and describes only what it read in this chat.'],
        ]],
        ['version' => '6.9.92', 'date' => '2026-12-15', 'title' => 'The fix chat reads the failing page and its error log first', 'changes' => [
            ['improved', 'On a hosting account with MCP connectors, the fix chat now reads the failing page\'s folder, its script and the error log next to it before it answers, so it finds the cause more often.'],
        ]],
        ['version' => '6.9.91', 'date' => '2026-12-14', 'title' => 'The fix chat proposes the fix it found', 'changes' => [
            ['improved', 'On a hosting account with MCP connectors, when the fix chat finds the cause and a change fixes it, the change appears at once as a step with an Apply button, instead of the chat asking whether to prepare it. Nothing changes until you press Apply.'],
        ]],
        ['version' => '6.9.90', 'date' => '2026-12-14', 'title' => 'Ops Copilot and the fix chat take as many steps as Sahdev Cloud allows', 'changes' => [
            ['improved', 'Ops Copilot and the fix chat now take the number of AI steps set in Sahdev Cloud (Portal > AI models > Steps and answer length), instead of a fixed 6. On a hosting account the fix chat can look further before it answers.'],
        ]],
        ['version' => '6.9.89', 'date' => '2026-12-14', 'title' => 'Sahdev, your AI engineer: choose its voice and language', 'changes' => [
            ['improved', 'The Ops Copilot drawer now introduces itself as Sahdev, your AI engineer: the drawer title, its welcome line and the mic button say Sahdev. The Ops Copilot pages keep their names.'],
            ['new', 'A Voice settings button (the sliders, top right of the drawer) picks the language Sahdev listens and reads in, and the voice, sorted into female, male and other voices. Test voice plays a sample. Your browser remembers the choice.'],
            ['new', 'While you talk to Sahdev, the colourful orb from the live chat widget appears above the message box. It grows with your voice as you speak, spins while Sahdev thinks, and beats while it reads the answer.'],
            ['improved', 'The voices are the ones your computer and browser offer. Edge has the most, including natural Indian English and Hindi voices. On Windows you can add more under Settings > Time & language > Speech.'],
            ['improved', 'The staff app gets the same: the Copilot screen and button are now called Sahdev, the talking-person button at the top chooses the voice and language, and the orb has the same colourful look.'],
        ]],
        ['version' => '6.9.88', 'date' => '2026-12-14', 'title' => 'MCP connectors in the staff app', 'changes' => [
            ['new', 'The staff app has MCP connectors: turn each server on or off, choose Safe or Full mode, which staff roles may use it and a block template, and edit the templates. The same settings as in WHMCS and Sahdev Cloud. Needs app 2.2.35.'],
            ['new', 'The staff app lists what Sahdev AI changed through MCP in the last 48 hours, with Undo and Redo.'],
            ['fixed', 'For a site inside a reseller\'s hosting, Sahdev AI now works in that site\'s own account, not the reseller\'s.'],
        ]],
        ['version' => '6.9.87', 'date' => '2026-12-14', 'title' => 'Ops Copilot: safer and quicker', 'changes' => [
            ['fixed', 'Ops Copilot now answers only requests made from your own WHMCS admin pages. A link on another website can no longer make it act for you.'],
            ['improved', 'Ops Copilot changes things in a customer\'s hosting panel only for staff whose role may confirm and run operations. Other staff can still ask it to look.'],
            ['fixed', 'Searching for a client with % or _ in the search finds only clients that contain those characters, not every client.'],
            ['improved', 'Copilot record lists with many rows open faster.'],
            ['fixed', 'Adding a note to a client with no notes yet no longer starts with an empty line.'],
            ['fixed', 'The Send test push button needs the page\'s own request, like other settings buttons.'],
        ]],
        ['version' => '6.9.85', 'date' => '2026-12-14', 'title' => 'Ops Copilot in the staff app', 'changes' => [
            ['new', 'The staff app has Ops Copilot: tap the glowing orb in the bottom bar. It is the same Copilot as in WHMCS, with the same conversations, answers and records.'],
            ['new', 'Changes Copilot suggests show what changes before they run. Staff confirm them in the app and can roll them back, as in WHMCS. Deletions still ask for the administrator password.'],
            ['new', 'Past conversations are listed in the app. Removing one hides it from that staff member\'s list; the changes it made stay in the journal.'],
            ['improved', 'Copilot in the app follows the same permissions as in WHMCS: using Copilot, running changes and rolling them back.'],
        ]],
        ['version' => '6.9.84', 'date' => '2026-12-14', 'title' => 'Talk to Ops Copilot', 'changes' => [
            ['new', 'The Ops Copilot drawer has a microphone button beside Send. Click it and speak: your words appear in the box as you talk, and the message sends when you pause. Click the mic again to stop early. If you start typing, the mic stops and you can edit the words before sending.'],
            ['new', 'When you ask by voice, Copilot reads its answer aloud in your browser\'s own voice. Long lists, tables and code are not read; when the answer has cards, it says the details are on screen.'],
            ['new', 'The speaker button at the top of the drawer turns on "Read replies aloud" for typed questions too. Your browser remembers the choice. The square Stop button ends the reading; pressing the mic or closing the drawer stops it too.'],
            ['improved', 'The dot beside the drawer title shows what Copilot is doing: red pulse while listening, amber while thinking, a soft beat while speaking.'],
            ['improved', 'Voice never approves anything. Confirm, Rollback and the deletion password still need your own click and typing, whatever is said.'],
            ['improved', 'Listening works in Chrome and Edge, and needs microphone permission for your WHMCS site the first time. Firefox can read replies aloud but cannot listen, so the mic is hidden there. Voice uses only what is built into the browser: no extra cost.'],
        ]],
        ['version' => '6.9.82', 'date' => '2026-12-14', 'title' => 'Site fixes work through MCP connectors', 'changes' => [
            ['new', 'On a server turned on under MCP connectors, the fix chat reads the site\'s own account through MCP. Its AI looks at what the question needs: logs, files, PHP version, databases, email and more.'],
            ['new', 'Every change the AI wants shows as a step with an Apply button. Nothing changes until a staff member presses Apply, and steps go in order.'],
            ['new', 'Applied steps appear in the same change history as other site fixes: on the Site fixes page, in the staff app and in Sahdev Cloud. Most can be undone or made again for 48 hours.'],
            ['improved', 'On these servers the fix chat no longer runs Sahdev\'s built-in checks; the AI does the looking. Servers not using MCP connectors work as before.'],
            ['improved', 'For the AI to suggest changes there, "Allow changes" must be on in MCP connectors and the server set to Full mode.'],
        ]],
        ['version' => '6.9.81', 'date' => '2026-12-14', 'title' => 'Your WHMCS servers work with MCP connectors, one account at a time', 'changes' => [
            ['new', 'New page: Sahdev > Operations > MCP connectors. Every cPanel server in this WHMCS is listed. For each one, choose whether the AI may use it, Safe (looks only) or Full (may change things), which staff roles may use it, and a block template. The same settings are in Sahdev Cloud > Portal > MCP connectors.'],
            ['new', 'The AI only reaches the hosting account of the ticket, client or service on the page, never other accounts on the server. For that account, WHMCS makes a cPanel key that stops working by itself after a few hours (2 by default).'],
            ['new', 'Block templates: ready-made Look only, No deletions, and Email & DNS only, or your own list of tools the AI may or may not use. Tools that make keys or sessions, or change the whole server, are always blocked.'],
            ['improved', 'Undo in Sahdev Cloud still works after an account\'s key has run out: Sahdev asks WHMCS for a new key first.'],
        ]],
        ['version' => '6.9.80', 'date' => '2026-12-14', 'title' => 'Ops Copilot and the fix chat can work in your hosting panels', 'changes' => [
            ['new', 'Hosting panels you connect in Sahdev Cloud (Portal > MCP connectors) can now be used by Ops Copilot and the fix chat. Ask, for example, "which email accounts does this domain have?" and the AI looks in the panel for you.'],
            ['new', 'Off until you turn it on in Sahdev Cloud > Sahdev settings > Operations > MCP tools. You choose there whether Ops Copilot, the fix chat, or both may use it.'],
            ['new', 'The AI only looks unless "Allow changes" is on. Even then it changes things only on logins set to full mode. Every change is listed in Sahdev Cloud for 48 hours, where staff can undo it.'],
        ]],
        ['version' => '6.9.79', 'date' => '2026-12-14', 'title' => 'Steadier when Sahdev Cloud is slow or away', 'changes' => [
            ['fixed', 'If Sahdev Cloud is slow to answer, a reply, note or action is no longer sent a second time.'],
            ['fixed', 'When Sahdev Cloud cannot be reached, WHMCS admin pages no longer pause on every page load while waiting for it. Sahdev tries again a few minutes later.'],
            ['fixed', 'An LM Studio address saved without the web prefix now copies to Sahdev Cloud. Settings that belong to this WHMCS only, such as privacy scrubbing choices, are no longer overwritten from Cloud.'],
            ['fixed', 'Staff app (2.2.30): an app update that stalls now stops with a message instead of hanging, and a failed install says so. A reply sent on a slow connection is not sent twice. Full-screen alerts work on newer Android phones.'],
        ]],
        ['version' => '6.9.78', 'date' => '2026-12-14', 'title' => 'Send an Autopilot draft from the staff app alert', 'changes' => [
            ['new', 'Staff app (2.2.27): with Settings › Notifications › "Show Send draft button" on, staff get an "Autopilot draft ready" alert with Send draft and Open. Send draft asks for the phone to be unlocked (and the app\'s fingerprint lock, if it is on), then waits 10 seconds with Undo before the reply goes out. Off until each staff member turns it on.'],
            ['new', 'The draft is not sent if the customer or a colleague added a reply or note after it was written. The alert then says "Ticket changed, open to review". Sending needs the same department access and AI permission as the draft itself.'],
            ['new', 'Staff app: "Hide details on lock screen" makes alerts to that phone show only what kind of alert it is, such as "New ticket", with no subject or client name. Open Sahdev to read it.'],
        ]],
        ['version' => '6.9.77', 'date' => '2026-12-14', 'title' => 'Home-screen widgets in the staff app', 'changes' => [
            ['new', 'The staff app (2.2.26) can put Sahdev on the phone\'s home screen: tickets waiting and yours with the oldest wait, an incident card that turns red while an incident is open and says All clear otherwise, an on-duty switch, live chats waiting for a person, your week, and buttons for a new ticket, search and QR scan. Each one says when it was last updated.'],
            ['improved', 'The widgets show numbers only, never a client\'s name or a ticket subject, and only what the staff member\'s role may see. While the app lock is on they leave out the incident name, and staff can hide every number in the app\'s Settings.'],
        ]],
        ['version' => '6.9.76', 'date' => '2026-12-14', 'title' => 'Staff app offline mode, with replies that never clash', 'changes' => [
            ['new', 'With the Sahdev app 2.2.25, staff can keep their recent tickets on the phone to read without a connection (Settings › Offline mode, off until they turn it on). The phone downloads only tickets that changed since its last sync.'],
            ['new', 'A reply written in the app without a connection is sent when the phone is back online. If the client or a colleague replied first, or the ticket was closed or merged meanwhile, the reply does not reach the client: it is saved as a private note on the ticket, starting "Written offline, not sent because …", and the staff member gets a notification to review it.'],
            ['improved', 'A reply the phone sends again after a dropped connection is never added twice.'],
        ]],
        ['version' => '6.9.75', 'date' => '2026-12-14', 'title' => 'Your week, top problems and time saved by Sahdev', 'changes' => [
            ['new', 'Statistics and the staff app show "Top problems last week": the five topics customers opened the most tickets about, with the week before, example tickets and what to do next. Most tickets linked to an incident: a server or product issue. Otherwise: a knowledge-base article could answer them first. No AI call and no ticket text leaves WHMCS.'],
            ['new', 'Each staff member can see their own week in the staff app (app 2.2.23): replies, tickets solved, fastest fix, average first reply, how many customers said thank you, and late-night replies and alerts. Nobody sees anyone else\'s card, and there is no ranking.'],
            ['new', 'Statistics shows "Time saved by Sahdev this month": Autopilot replies and drafts, diagnostic checks and site fixes, each counted with a careful estimate of the minutes it saves. Counting starts with this version.'],
        ]],
        ['version' => '6.9.74', 'date' => '2026-12-14', 'title' => 'Ring again is for incidents only', 'changes' => [
            ['fixed', 'A chat visitor asking for a person rings once again, as before 6.9.72. "Ring again if nobody answers" (Incident Center › Alert sounds) now covers only a new incident, a server warning and a colleague asking for your help on an incident.'],
        ]],
        ['version' => '6.9.73', 'date' => '2026-12-14', 'title' => 'Live chat AI knows your status page', 'changes' => [
            ['new', 'Live chat AI now knows what your status page shows. Asked about outages or server status, it names the incidents that are open now, with their stage, latest public update and link, or says no incidents are reported, with your status page address. It no longer says it has no access to status information.'],
            ['new', 'A signed-in client with an incident on one of their servers hears about it the same way ticket AI does, including incidents that ended in the last day.'],
            ['improved', 'Only incidents customers can already see on the page count: never possible, hidden or left-out ones, and nothing while your status page is off.'],
        ]],
        ['version' => '6.9.72', 'date' => '2026-12-14', 'title' => 'Alerts ring again if nobody answers', 'changes' => [
            ['new', 'When a chat visitor asks for a person and nobody answers, the alert now rings again: 2 rounds, 2 minutes apart, unless you choose otherwise. It stops as soon as someone accepts or dismisses the chat.'],
            ['new', 'A new incident, a server warning or a colleague asking for your help also plays again while you are away from WHMCS, and stops once you look at a WHMCS admin page.'],
            ['new', 'Choose Off, 2 rounds or 3 rounds, and 1, 2 or 5 minutes apart, under Incident Center, Alert sounds, "Ring again if nobody answers". The choice is yours alone. The Sahdev app 2.2.21 has the same choice under Settings, Notifications.'],
        ]],
        ['version' => '6.9.71', 'date' => '2026-12-14', 'title' => 'Chats survive a reload, Ask bar opens, orb everywhere', 'changes' => [
            ['fixed', 'Live chat now comes back after a page reload, for guests and signed-in clients, in every chat style and in the chat you embed on other websites. Before, the open chat and its messages were lost on reload.'],
            ['fixed', 'Sahdev Ask bar: clicking or tapping the bar now opens the chat in its place, with your history, starter questions and the message box. Anything already typed is carried over.'],
            ['improved', 'The six Sahdev chat styles now use the live orb as the assistant mark everywhere: in the chat header, on the Home screen and next to each AI answer.'],
            ['improved', 'Press Esc to close the open chat. In Sahdev Transcript and Sahdev Ask bar, press / to open it.'],
            ['improved', 'The welcome message stays at the top when an earlier chat comes back.'],
        ]],
        ['version' => '6.9.70', 'date' => '2026-12-14', 'title' => 'Live chat style changes show at once', 'changes' => [
            ['improved', 'When you save live chat style or other settings in Sahdev Cloud, Sahdev Cloud now tells WHMCS straight away, so the change shows without waiting for the next WHMCS scheduled run.'],
            ['improved', 'The live chat script you embed on other websites is checked for changes on every page load, so a new style shows at once. Browsers still skip the download when nothing changed.'],
        ]],
        ['version' => '6.9.69', 'date' => '2026-12-14', 'title' => 'Honest drafts, without the noise', 'changes' => [
            ['fixed', 'A reply draft no longer says that work was done, checked or passed on when the ticket does not show it. It says what the team will do next. When the work is done, pick the "Resolved Query" intent or write what you did in your instruction.'],
            ['new', 'A yellow warning appears above a draft that still says work was done or is under way: send it only if that is true. Such a draft gets an AI Score of 60 at most.'],
            ['fixed', 'Drafts no longer end with their own "Best regards" and a name above your signature.'],
            ['fixed', 'An automatic message that your helpdesk posts as a staff reply after every customer message is now read once, not every time. Real messages take the free places, "Messages Sahdev reads" lists what a draft reads, and the staff reply count in the ticket list no longer counts the copies.'],
            ['improved', 'Drafts ask the customer to reply to the same ticket, not to open a new one.'],
            ['fixed', 'Quick jump (Alt+K) no longer loses the text you type right after the Copilot drawer was closed.'],
        ]],
        ['version' => '6.9.68', 'date' => '2026-12-14', 'title' => 'Context Engine 2: complete summaries, lower cost', 'changes' => [
            ['fixed', 'Long tickets and live chats are now summarized from the first message to the last, in parts. Before, the summary of a long conversation could miss its opening message or the messages in the middle.'],
            ['fixed', 'A conversation that is ready for its summary no longer waits behind many short or still active ones.'],
            ['fixed', 'A summary that failed several times is tried again when a new message arrives.'],
            ['improved', 'Customer memory is now a short note with the same lines every time: Problem, Done, Outcome, Open and Facts. The AI reads less text and sees at once how an earlier conversation ended.'],
            ['new', 'You can pick a separate, cheaper AI model for these notes: Sahdev Cloud, AI models, "Customer memory". Replies keep the model you chose for them.'],
            ['improved', 'Engine 2 reads the database far less when it prepares an AI reply, and the background job stops at the first failed summary instead of waiting on every one.'],
        ]],
        ['version' => '6.9.67', 'date' => '2026-12-13', 'title' => 'Context Engine 2: memory you control, and see', 'changes' => [
            ['new', 'Engine 2 now deletes its notes of a customer\'s tickets and live chats after an age you choose: Sahdev Cloud, Settings, Privacy & AI context, "Delete memory after (days)". We recommend 90 days; the choice is yours. Memory of a ticket or client you delete in WHMCS goes at once.'],
            ['new', 'Choose whose conversations memory holds: the whole client account, or only the same person, for accounts shared by people who should not see each other\'s issues.'],
            ['new', 'A "What Sahdev remembers" box on the ticket page and a Memory tab in the staff app show what the AI knows about the customer\'s other tickets and chats, with dates, and which ones are AI summaries.'],
            ['improved', 'A live chat that became a ticket stays linked to it, and the AI reads it first on that ticket.'],
            ['improved', 'Reply suggestions in live chat use the customer\'s memory too, and help articles are matched on the error lines and the customer\'s latest message rather than only the first one.'],
            ['new', 'The Sahdev Cloud page shows how much text Engine 2 sends to the AI compared with Engine 1, and how much memory it holds.'],
        ]],
        ['version' => '6.9.66', 'date' => '2026-12-13', 'title' => 'Context Engine 2: the AI remembers each customer', 'changes' => [
            ['new', 'Context Engine 2, a new way to prepare what the AI reads about a ticket or live chat. It stays off until you choose it in Sahdev Cloud: Settings, Privacy & AI context, Context Engine. Engine 1 stays the default and works exactly as before.'],
            ['new', 'With Engine 2, the AI sees the customer\'s recent tickets and live chats, with dates and times, the most related first. A ticket knows what the customer asked in live chat, and live chat knows the customer\'s tickets. Only that logged-in client\'s own conversations are used; guest chats and Copilot chats never are.'],
            ['new', 'When your plan includes AI summaries, each ended live chat and quiet ticket gets a short summary in the background, brought up to date when new messages arrive. Without summaries, short dated digests are used.'],
            ['improved', 'Engine 2 leaves out quoted earlier emails, signatures and phone footers, keeps the end of long logs where the error usually is, and sums up older replies instead of dropping them. Fewer words reach the AI, with more of what matters.'],
            ['improved', 'Engine 2 lists the domains, IP addresses and error lines found in a ticket for the AI, skips billing details for technical questions and the reverse, and keeps a short list of the earlier messages in long live chats.'],
        ]],
        ['version' => '6.9.65', 'date' => '2026-12-13', 'title' => 'The live orb in the Sahdev chat styles', 'changes' => [
            ['new', 'In the six Sahdev chat styles, the chat button now shows the Sahdev live orb, breathing slowly, in place of the chat icon. Button text stays where the style has it. In Sahdev Ink and Sahdev Home screen the round button is the orb itself, and the Sahdev Ask bar shows a small orb at its left.'],
            ['new', 'While the AI writes an answer, the Sahdev chat styles show the orb, faster and brighter, in place of the three typing dots. Visitors who ask their device for less motion see a still orb.'],
            ['improved', 'The orb shows in the Sahdev styles whether or not the Siri orb option is on. Other chat styles do not change.'],
        ]],
        ['version' => '6.9.64', 'date' => '2026-12-13', 'title' => 'Six new live chat widget styles', 'changes' => [
            ['new', 'Six new looks for the client area live chat widget: Sahdev Paper, Sahdev Ink, Sahdev Transcript, Sahdev Home screen, Sahdev Side drawer and Sahdev Ask bar. Each uses your own brand colour, logo, title, welcome message and starter questions. Your current style does not change until you pick a new one in Sahdev Cloud\'s live chat settings.'],
            ['new', 'Sahdev Home screen opens on a start page with cards: chat, open a ticket, help articles (when the knowledge base is on) and WhatsApp (when it is on). Your starter questions show there as common questions.'],
            ['new', 'Sahdev Side drawer opens the chat as a full-height panel from the side of the page, from a tab on the page edge. Sahdev Ask bar puts a question box at the bottom centre of the page; pressing Enter opens the chat and sends the question.'],
            ['improved', 'In the new styles, text on your brand colour is white or near-black, whichever reads better, so light brand colours stay readable.'],
        ]],
        ['version' => '6.9.63', 'date' => '2026-12-13', 'title' => 'Incident banner for clients, pick tickets for Reply to all', 'changes' => [
            ['new', 'When an incident you published on your Sahdev status page touches a server a client uses, that client sees a banner on their client area home page and ticket pages, with a link to the status page. Possible incidents, hidden ones and ended ones never show, and nothing shows while your status page is off.'],
            ['improved', 'The ticket AI now knows about status page incidents on the client\'s servers, including whether they are still going on or ended in the last day, and gives the status page link when it fits.'],
            ['new', 'Reply to all tickets: the preview lists every ticket with a tick box. Untick the ones that should not get the reply, and add more tickets by number before you preview. Added tickets join the incident.'],
        ]],
        ['version' => '6.9.62', 'date' => '2026-12-13', 'title' => 'Formatted live chat, ticket insights in the staff app', 'changes' => [
            ['improved', 'Live chat messages in the Live Console now show their formatting: bold, italics, lists, code and links.'],
            ['new', 'The staff app\'s ticket list shows the same AI insight as the WHMCS ticket list: sentiment, high urgency and a short summary. Tap the summary for the client\'s tone, staff replies and tags. Needs app 2.2.19 and the Ticket AI permission.'],
            ['new', 'The staff app\'s ticket list shows who each ticket is assigned to.'],
        ]],
        ['version' => '6.9.61', 'date' => '2026-12-11', 'title' => 'Ticket drafts never show the AI\'s raw output', 'changes' => [
            ['fixed', 'A draft sometimes showed the AI\'s raw answer (lines such as "SCORE" and "REPLY_NOTES") or only the word "Array" in place of the reply. Sahdev now always shows the reply itself. When a model answers without one, Sahdev asks your backup model, or tells you it could not write a reply.'],
            ['fixed', 'A draft saved with that problem is written again the next time you open the ticket.'],
            ['fixed', 'In the staff app, the "Read the whole ticket" switch under Redraft now shows its name and description. Needs app 2.2.18.'],
        ]],
        ['version' => '6.9.60', 'date' => '2026-12-09', 'title' => 'Fix chat answers from its own checks first, with more fixes', 'changes' => [
            ['new', 'The fix chat now checks the site itself first and names known causes, each with the error line that shows it. When that explains the problem, the answer comes at once and uses no AI. Questions such as "why", and "Ask the AI to look deeper", still go to the AI, which starts from those findings.'],
            ['new', 'New fixes, each with Undo for 48 hours: switch off a WordPress plugin or drop-in that stops the site, raise WordPress\'s own memory limit, set WordPress\'s address when it sends visitors to another site (staff only by default), and open the site\'s own start page before a hosting placeholder page.'],
            ['new', 'More cards from the error lines: a newer PHP version when the code needs one, larger uploads and forms, more form fields, a .htaccess line the server does not allow, the HTTPS redirect off while the certificate is missing, and a missing start page when the site lists its files.'],
            ['improved', 'Sahdev names more causes it cannot change itself: a full disk, a suspended account, a resource limit, a firewall rule, a missing PHP extension, a redirect loop, maintenance mode and database errors.'],
            ['improved', 'A site whose address points to a proxy or another host is found by asking every cPanel server in WHMCS. A suspended service is found too, with its reason.'],
            ['improved', 'Each answer in the fix chat says how it was made: "Sahdev\'s checks (no AI)" or "Sahdev AI".'],
        ]],
        ['version' => '6.9.59', 'date' => '2026-12-09', 'title' => 'Fix chat finds reseller sites on a server listed twice', 'changes' => [
            ['fixed', 'A site on a reseller\'s sub-account was not found when the same server is listed twice in WHMCS and the reseller is billed on the other entry. Sahdev now asks every entry for that server.'],
            ['improved', 'When Sahdev cannot find the account for a site, it says why: which server the site points to, which cPanel account holds it, and whose sub-account it is.'],
        ]],
        ['version' => '6.9.58', 'date' => '2026-12-09', 'title' => 'Fix chat: where the site is hosted, steps, Redo, and no more lost answers', 'changes' => [
            ['new', 'Each answer starts with where the site is hosted: its DNS address and name servers, the cPanel account, server and client in use, and every other account that holds a copy. "Use this account" switches the chat to another copy.'],
            ['new', 'Several fixes in one answer are numbered steps in a safe order (the database before the start page). Fix all in order runs them one by one and stops at the first that does not work. A step can be skipped.'],
            ['new', 'Redo: an undone change can be made again until its undo hours end. After that the line stays only as a record.'],
            ['new', 'Changes in this chat: a list at the top of the chat with each change\'s state now, and its Undo or Redo while they last. It refreshes by itself.'],
            ['new', 'A site on a reseller\'s sub-account (an account with no service of its own in WHMCS) is found through the reseller, and the chat says whose sub-account it is and which service is billed.'],
            ['new', 'Each answer brings its own suggestions. A click adds one to the message box, so you can combine several before sending.'],
            ['improved', 'The chat keeps the account it found for a site for 6 hours, so the next messages start at once. "Find the account again" searches anew.'],
            ['improved', 'Sahdev checks the site on its own server and reads what the problem calls for, and it knows the state of every change made in the chat, so answers stay current.'],
            ['improved', 'One request at a time: the message box waits while Sahdev works and shows what it is doing.'],
            ['improved', 'Ask the customer also lists the client\'s newest closed tickets; a reply reopens the ticket.'],
            ['fixed', '"No answer. Your admin session may have ended" showed during long answers, and the answer appeared only after a reload. The page now waits for the answer, and other admin pages no longer hang while Sahdev works.'],
            ['fixed', 'A start page renamed to "index" with no extension was not found. Now it is.'],
            ['fixed', 'On a server that could not look up site names, the site check said "no answer" after a fix. Sahdev now checks the site on the account\'s own server.'],
        ]],
        ['version' => '6.9.57', 'date' => '2026-12-09', 'title' => 'Fix chat asks the customer properly, and puts back a missing start page', 'changes' => [
            ['new', 'Ask the customer opens a window that lists the client\'s open tickets and live chats. Pick one, or leave it, and Sahdev opens a new ticket for the client in your name.'],
            ['new', 'The offer also goes to the client\'s live chat. When they have no open chat, Sahdev starts one, and they see the offer the next time they open the chat while logged in.'],
            ['new', 'Sahdev finds a site whose start page is missing or was renamed, for example to a backup name, and offers to put it back. Undo removes the added page again. When the site also has a database fault, the card says to fix that first.'],
            ['improved', 'Type a ticket with or without #, by its number alone, or paste its link. A live chat can be pasted as a link from the live chat console, the staff app or Sahdev Cloud.'],
            ['improved', 'Apply, Undo and Ask the customer ask in the page\'s own windows instead of the browser\'s pop-up boxes.'],
            ['fixed', 'On a server that is slow to look up site names, the fix chat sometimes found no account, and Apply failed. It now keeps enough time to ask the server.'],
            ['fixed', 'A customer could not approve a database fix that staff offered them. Now they can.'],
            ['fixed', 'Fix offers in the client live chat did not reach the customer in most chats. Now they do.'],
        ]],
        ['version' => '6.9.56', 'date' => '2026-12-09', 'title' => 'Redraft now does what you ask, faster', 'changes' => [
            ['fixed', 'Redraft lost what you typed: your request never reached Sahdev, so it redrafted the same reply again. Now your request reaches Sahdev every time, and a Redraft takes seconds instead of a full new analysis.'],
            ['improved', 'Sahdev carries out your newest request and keeps your earlier ones. When you correct a fact, such as a domain, a name, a date or an amount, the corrected fact is used everywhere in the reply.'],
            ['new', 'Read the whole ticket: a switch under Redraft. Off (the default) is faster and cheaper: Sahdev reads the client\'s newest message and what it already found. When your request is about what the client said or asked, a date, an amount or an invoice number, Sahdev reads the whole ticket by itself.'],
        ]],
        ['version' => '6.9.55', 'date' => '2026-12-09', 'title' => 'Fix chat shows who wrote each message', 'changes' => [
            ['improved', 'Fix chat shows the admin\'s name and Gravatar picture on each message instead of "You". Without a Gravatar it shows the admin\'s initials.'],
        ]],
        ['version' => '6.9.53', 'date' => '2026-12-09', 'title' => 'No more frozen pages, each ticket on its own, and typed text kept', 'changes' => [
            ['fixed', 'While Sahdev wrote a reply or ran a check, your other WHMCS admin pages kept loading until it finished. They open at once now.'],
            ['improved', 'Leaving a ticket while Sahdev writes no longer stops the reply: it is finished and shown when you come back. A second tab or your own auto draft waits for it instead of paying for the same reply twice.'],
            ['improved', 'Autopilot waits before replying without holding up everything else: other tickets, insights and checks carry on during the pause. A slow or broken ticket no longer stops the rest of the run.'],
            ['new', 'What you type in the ticket reply box, Open Ticket, the Sahdev panel, Copilot, the live chat console and Autopilot draft edits is kept in your browser until you send it, erase it or press Discard. Going back or closing the page loses nothing.'],
        ]],
        ['version' => '6.9.51', 'date' => '2026-12-09', 'title' => 'Fix chat looks and works like a live chat', 'changes' => [
            ['improved', 'Fix chat now looks like Sahdev\'s live chat: message bubbles, your message shows at once, and a typing sign says what Sahdev is doing while it reads the account.'],
            ['new', 'Suggestion buttons under the chat ask the usual next questions in one click: check again, show the error log, databases, what next.'],
            ['improved', 'Answers are easier to read: lists, headings and code show properly, the parts Sahdev read on the server show as small tags, and fixes show as clear cards with Apply and Ask the customer.'],
            ['improved', 'Enter sends and Shift+Enter starts a new line. Changes made in the app, Cloud or by the customer appear in the open chat without reloading.'],
        ]],
        ['version' => '6.9.50', 'date' => '2026-12-09', 'title' => 'Fix chat: the AI answers again, and database questions get database answers', 'changes' => [
            ['fixed', 'The fix chat\'s AI could not answer with some AI models, and the chat fell back to the standard report every time. It answers now.'],
            ['improved', 'When the AI cannot answer, a question about databases, users, the name prefix or passwords gets the account\'s database facts and the fixes for them, instead of the whole report again.'],
        ]],
        ['version' => '6.9.49', 'date' => '2026-12-09', 'title' => 'A tidier ticket panel, and Redraft shows it is working', 'changes' => [
            ['fixed', 'While Sahdev revises the reply, the Redraft button shows it is working. Before, Redraft looked frozen while Analyze & Generate Reply showed a spinner.'],
            ['improved', 'While Sahdev drafts, only the Analyze button shows progress. The second spinner at the bottom of the panel and the repeated progress line are gone.'],
            ['improved', 'The proposed reply now sits right under the Analyze form, without a large empty gap, and the paragraph buttons and suggestions are smaller.'],
            ['improved', 'When a draft fails, the message says what went wrong without the technical status line in front.'],
        ]],
        ['version' => '6.9.48', 'date' => '2026-12-09', 'title' => 'Fix chat answers your questions and fixes a moved site\'s database step by step', 'changes' => [
            ['improved', 'The fix chat now talks with you. Each message goes to Sahdev\'s AI with the chat so far, and the AI reads what it needs in the customer\'s cPanel account (databases and their users, error logs, files and settings, how the site answers) before it answers. Ask a follow-up and you get an answer to that question, not the same report again. Under each answer you see what was read.'],
            ['new', 'A WordPress site moved into another cPanel account often still asks for its old database, because cPanel puts the account name in front of every database and user. Sahdev now finds the copy in the new account and offers a fix that points WordPress to it. Only the two names change, the password stays, and you can undo it for 48 hours.'],
            ['new', 'When the names are right but the site still cannot connect, the database user\'s password differs from the one WordPress uses. Sahdev offers to set the user\'s password to WordPress\'s own, only when that user has rights on this one database. The password is never shown or kept, and this fix has no undo.'],
            ['improved', 'After you apply a fix in the chat, Sahdev checks the site again by itself. While it still shows an error, the next fix appears right away.'],
            ['improved', 'When a site cannot reach its database, Sahdev lists the account\'s databases with the users that have rights on each.'],
        ]],
        ['version' => '6.9.47', 'date' => '2026-12-09', 'title' => 'Fix chat: look at a site and fix it by chatting, with one change record everywhere', 'changes' => [
            ['new', 'Site fixes is now a chat. Type a site or a problem, and Sahdev looks inside the right cPanel account and answers with what it found and the fixes it can make. Apply a fix with one button, or send it to the customer to approve. Your name is saved with every change. The old form is still there, under "Look without chat".'],
            ['new', 'In the live chat, a customer whose own site has a problem Sahdev can fix gets the fix as a card under the answer. The customer approves it with their PIN, and can undo it from the chat. For this, tick "read the customer\'s own cPanel account" in Diagnostic Tools.'],
            ['new', 'Every change and every undo is one record in WHMCS, with who made it and where: the chat, the staff app, Sahdev Cloud, the live chat, a ticket or the client area. The staff app and Sahdev Cloud show the same list and can undo a change. The staff app gets an alert when a customer approves a change, or when a change fails or is undone.'],
            ['improved', 'When a site has moved to another cPanel account, Sahdev now looks at the account on the server the site\'s DNS points to, and names the old copy. Before, it could look at the old account.'],
            ['improved', 'When a WordPress site shows a server error or "Error establishing a database connection", Sahdev reads which database and user the WordPress settings file asks for and checks them against the account: a missing database, a user without rights, or (when both are fine) a password that no longer matches. The password itself is never shown.'],
            ['fixed', 'You can paste the site\'s full address, as copied from the browser; before, only the bare name worked.'],
        ]],
        ['version' => '6.9.46', 'date' => '2026-12-09', 'title' => 'Redraft rounds take seconds and do what you ask', 'changes' => [
            ['improved', 'Redraft now carries out every request in full. Something you ask Sahdev to add, such as a guide, a promise or a policy, is written out (a guide as numbered steps), and parts of the draft your request contradicts are rewritten.'],
            ['improved', 'Redraft in the ticket panel and "Change draft" in the staff app now rewrite only the reply, so a round takes a few seconds instead of about fifteen. What Sahdev found about the ticket stays as it was; the AI score is hidden for a revised reply, because it scored the earlier one.'],
            ['fixed', 'The pencil and remove buttons next to each paragraph of Sahdev\'s reply no longer cover the end of the text.'],
            ['fixed', 'Words Sahdev marks as bold now show in bold in the panel, not between asterisks. Insert puts them in the reply box as before.'],
        ]],
        ['version' => '6.9.44', 'date' => '2026-12-09', 'title' => 'Shape Sahdev\'s ticket draft with it, in rounds', 'changes' => [
            ['new', 'In the ticket panel, Sahdev\'s proposed reply now shows paragraph by paragraph. Remove any paragraph (an old detail, the greeting, a guide) or edit it in place; Undo brings a removed one back. Copy and Insert use your edited version.'],
            ['new', 'Under the reply, tell Sahdev what to change, or pick a suggestion such as "Warmer greeting", "Remove old context" or "Drop the step-by-step guide", and press Redraft. Sahdev rewrites your edited draft with the whole ticket in view and keeps your earlier requests, so you can refine it over several rounds. Analyze starts a fresh draft.'],
            ['new', '"Messages Sahdev reads" lists the ticket\'s replies. Untick old or misleading ones and Sahdev leaves them out of every draft for that ticket. When you leave replies out, the ticket summary is not used, because it covers every message.'],
        ]],
        ['version' => '6.9.43', 'date' => '2026-12-09', 'title' => 'Install, update and remove the root helper from Diagnostic Tools', 'changes' => [
            ['new', 'Diagnostic Tools has a new table, "Root helpers", with every cPanel server in WHMCS. You can install the root helper on a server from there: Sahdev first shows the server\'s SSH key, then you type the root password or paste root\'s key for that one install. Sahdev does not keep, log or show them.'],
            ['new', 'Sahdev does not send the password to a server that shows another SSH key than the one it saw before for that server, or than the one you just checked.'],
            ['new', '"Update now" updates the helper without a password. The server installs only a helper signed for a Sahdev release, and only a newer one. With "Updates by itself" on, Sahdev does that once a day after you update Sahdev.'],
            ['new', '"Remove" takes the helper off a server it was installed on from Diagnostic Tools, without a password. A helper installed by hand is removed with the root password.'],
            ['improved', 'Helpers installed before this release cannot update themselves. Install them once more from the new table; later releases update them by themselves.'],
        ]],
        ['version' => '6.9.42', 'date' => '2026-12-09', 'title' => 'Live chat keeps answering after it becomes a ticket', 'changes' => [
            ['fixed', 'After a customer turned a live chat into a ticket, Sahdev stopped answering in that chat and the messages waited for a staff member who was never asked to join. Sahdev now keeps answering there; the ticket stays with your team as before.'],
        ]],
        ['version' => '6.9.41', 'date' => '2026-12-09', 'title' => 'Customers get their own PIN under Support > Hosting Access & PIN', 'changes' => [
            ['new', 'The client area has a new page, "Hosting Access & PIN", in the Support menu. It works with the WHMCS themes and with other client area themes such as Lagom 2; a theme without a Support menu shows it as a menu item of its own.'],
            ['new', 'Each customer now has one PIN of 6 digits that stays the same, instead of a new PIN for every change. Sahdev makes it the first time the customer opens the page, and no two customers have the same PIN.'],
            ['new', 'To see the PIN the first time, the customer asks for a one-time code by email and types it on the page. They then choose: ask for a code every time, or show the PIN without a code. A new PIN, a change of that choice and the other settings on the page always need a code.'],
            ['new', 'The account owner chooses on the page which other users of the account may approve or undo changes. Each of those users has their own PIN; their codes go to the owner\'s email, naming the user. A user the owner switches off loses their PIN at once.'],
            ['new', 'The account owner can switch off hosting checks by Sahdev\'s AI for their tickets and chats on the same page. It is on unless they switch it off; any change still needs their PIN.'],
            ['improved', 'A PIN that arrives in a reply sent by email is still not used, and that PIN is now replaced at once, because it may be kept in mail copies. Three wrong PINs still pause approvals for 15 minutes and email the owner.'],
            ['improved', 'The offer in the ticket or chat now tells the customer where to find their PIN. Site Fixes no longer has the choice of how the customer gets the PIN.'],
        ]],
        ['version' => '6.9.40', 'date' => '2026-12-09', 'title' => 'An optional root helper: an account\'s server logs, processes and file owners in Site Fixes', 'changes' => [
            ['new', 'Sahdev now comes with a small root helper that you may install on a cPanel server. Copy its folder from the Sahdev download to the server and run its installer as root; its uninstaller takes it out again. It does only a few things, each for one hosting account, and refuses every other account. Servers without it work as before.'],
            ['new', 'Diagnostic Tools has a new test, "Test the root helper". On one test hosting account Sahdev checks that the installed helper is the one this release ships, that it refuses another account, and that it can give a test file back to the account and undo that. Only servers that pass this test are used this way.'],
            ['new', 'Site Fixes has a new button, "Look with the root helper". It shows the web server\'s error lines about the account (including blocked requests), its mail log lines, its resource limits over the last day, its running processes, and files in its web folders that belong to root or nobody. Looking changes nothing.'],
            ['new', 'Files and folders of root or nobody in the site can be given back to the account, and the change can be undone for 48 hours. A process of the account can be stopped; that cannot be undone, and Site Fixes says so first. Both can be offered to the customer to approve with a PIN.'],
            ['new', 'On a server without the root helper, Sahdev says only that your team has disabled this feature on that server, using the company name from your WHMCS settings, and never why. It then looks and fixes in its other ways.'],
        ]],
        ['version' => '6.9.39', 'date' => '2026-12-09', 'title' => 'Live chat stops repeating "Which of these addresses should I check first?"', 'changes' => [
            ['fixed', 'In live chat Sahdev could keep asking "Which of these addresses should I check first?". It now asks at most once in a row. If the next reply is still unclear, it checks the first address it offered, or simply answers when no address was given.'],
            ['improved', 'The question now lists the addresses, and the customer can answer "the first one", "2nd" or "both".'],
            ['improved', 'When the chat is already about a site, mentioning a second address alongside it checks the known site instead of asking.'],
        ]],
        ['version' => '6.9.38', 'date' => '2026-12-09', 'title' => 'Site Fixes looks and fixes permissions as the customer\'s own user, over SSH', 'changes' => [
            ['new', 'Diagnostic Tools has a new test, "Test the customer\'s shell". On one test hosting account Sahdev logs in over SSH as that account\'s own user, runs a look, changes the permissions of a test file and undoes it, and leaves the account\'s list of allowed keys exactly as it was. Only servers that pass this test are used this way.'],
            ['new', 'Site Fixes has a new button, "Look with the customer\'s shell". It shows the PHP and Node versions, the site folder, the largest folders, the WordPress version, address and plugins, and the packages and error output of each Node app. Looking changes nothing.'],
            ['new', 'The shell look lists files and folders that others may write to. The server refuses to run such PHP files, and the site answers with error 500. Sahdev offers to take that write access away: folders become 755, files 644. Like every change, it is checked against the site, can be undone for 48 hours, and can be offered to the customer to approve with a PIN.'],
            ['new', 'For each visit Sahdev adds a new key that works only from your WHMCS server, and takes it out again when the visit ends; a key left behind is taken out within 15 minutes. An account that may not use a shell is never switched on, and the customer\'s own login and keys are never changed.'],
        ]],
        ['version' => '6.9.37', 'date' => '2026-12-09', 'title' => 'Customers approve a site fix themselves, with a PIN', 'changes' => [
            ['new', 'Site Fixes can offer a fix to the customer: enter the ticket number, or the link to a live chat, and click "Ask the customer". Sahdev writes in the ticket or chat what changes, whether it can be undone, and how to approve it. Nothing changes until the customer approves.'],
            ['new', 'The customer approves on a new page in the client area, logged in, with a one-time PIN of 6 digits. A PIN is valid for 10 minutes and for that one change. It is emailed to the address of the client account, or shown on the page, as you choose. The customer types it on that page, in a ticket reply from the client area, or in the chat.'],
            ['new', 'Three wrong PINs pause approvals for that client for 15 minutes, void every PIN given out, email the account owner and leave a note in the ticket. A PIN in a reply sent by email is never used, and it is void. Every PIN is hidden in the ticket and the chat, and is never sent to the AI.'],
            ['new', 'After the approval Sahdev makes the change with the same safety net as a staff click, then writes the result in the ticket or chat, with the date until which it can be undone. Staff get a note with each step.'],
            ['new', 'Customers see the changes made on their hosting under Changes in the client area, and can undo a change within 48 hours with a new PIN. The account owner chooses which other users of the account may approve or undo.'],
            ['new', 'Under "Who may make each change" on Site Fixes you choose, for each kind of change: nobody, staff only, staff or the customer with a PIN (the default), or the customer with a PIN and then staff.'],
        ]],
        ['version' => '6.9.36', 'date' => '2026-12-09', 'title' => 'Site Fixes restarts Node apps, installs their packages, runs the free certificate check and repairs databases', 'changes' => [
            ['new', 'Site Fixes now offers four actions, each only when the server shows the problem: restart a Node app when the site answers with an error while the app is on; install the app\'s packages when its error output says one is missing; run cPanel\'s free certificate check (AutoSSL) when the site has no valid certificate; repair a database when the error lines say one of its tables is crashed.'],
            ['new', 'These actions cannot be undone, and the page says so before you click. Sahdev still writes them in the journal first, checks the site before and after, and sends the action to a person when the site answers worse, at once or at the second look five minutes later.'],
            ['new', 'A Node app that is switched off in cPanel\'s Application Manager is offered to be switched on. That is a normal change, with Undo for 48 hours.'],
            ['improved', 'The account checks now ask the server for several things in one request. On a server that takes about a second per request, a ticket\'s checks now finish in time. A server that does not allow this is asked one thing at a time, as before.'],
        ]],
        ['version' => '6.9.35', 'date' => '2026-12-08', 'title' => 'The 403 check knows the line LiteSpeed really writes', 'changes' => [
            ['improved', 'For a site that answers 403, Sahdev now also recognises the line a LiteSpeed server writes when a folder has no start page and its file listing is switched off ("Auto Index is disabled"). The line was seen on a real server and confirms a missing start page.'],
            ['fixed', 'When the web server\'s log said "no start page" while a start page was in the folder, Sahdev called the server\'s start page list the cause. Those log lines can be older than the page. Sahdev now names them as a place to look and no longer counts them as the cause.'],
        ]],
        ['version' => '6.9.34', 'date' => '2026-12-08', 'title' => 'A slow error log no longer stops the other checks', 'changes' => [
            ['fixed', 'On a busy server, the web server\'s error log can take longer to answer than Sahdev waits. Try it and the diagnostic checks then stopped there and listed every other check as "not read". Now only the error log is left out, and all other checks still run.'],
            ['improved', 'The quick checks (.htaccess, the site folder, the PHP error log file) now run before the web server\'s error log, so a slow log cannot use up their time.'],
            ['improved', 'Sahdev asks for fewer error lines at once, the number cPanel itself uses, so a busy server answers sooner. Site Fixes does the same.'],
            ['improved', 'When a server really stops answering in the middle of the checks, the "not read" list now says so, instead of "time budget used".'],
        ]],
        ['version' => '6.9.33', 'date' => '2026-12-08', 'title' => 'Sahdev finds out why a site answers "403 Forbidden"', 'changes' => [
            ['new', 'When a customer writes that their site does not work, Sahdev now asks the site itself how it answers, and checks that its name points to the hosting account. The answer is part of the diagnostic checks, and of Try it on the Diagnostic Tools page.'],
            ['new', 'For a site that answers 403, Sahdev looks into the site folder and names the cause it can see: the start page is missing (also when a page is there under another name, or with a capital letter in its name), the folder or the start page has permissions the web server cannot use, or a rule in .htaccess refuses every visitor. Rules that refuse only some visitors are pointed out as a place to look.'],
            ['new', 'When Sahdev cannot see the cause, it says so: what it checked and found normal, and that a technician should look at the server\'s own rules, such as the web firewall or blocked countries and addresses. It does not guess. When a proxy stands in front of the site, Sahdev says that too.'],
            ['fixed', 'On LiteSpeed servers the error lines shown for a site were the oldest ones, and could belong to another site of the same account. Sahdev now shows the newest lines of that one site, and Site Fixes suggests fixes from those lines only.'],
            ['fixed', 'Try it listed .htaccess, a missing error log and a hosting package without a PHP version chooser as "not read". The .htaccess is read now, and the other two are reported as what they are.'],
            ['improved', 'These are looks only: nothing in the customer\'s account is changed by them. Putting a missing start page back stays with the customer or your team, because Sahdev does not create site content.'],
        ]],
        ['version' => '6.9.32', 'date' => '2026-12-08', 'title' => 'Every server outage on the status page is an incident here, with its check history', 'changes' => [
            ['fixed', 'The status page no longer shows a server as down after one failed check that the Incident Center ignored. A server shows as down there only once its outage is an incident here, so everything customers see has an incident behind it.'],
            ['new', 'Check history under each server on the Servers tab: every failed check of the last 90 days with its error and how long Sahdev waited, when it came back, and why a short failure opened no incident.'],
            ['new', 'An incident found by the server check now lists the failed checks that confirmed it on its timeline, and its page shows the server\'s check history around the incident.'],
            ['improved', 'A server with a failing check is checked again within two minutes instead of at the next regular check, so a real outage becomes an incident sooner and a short failure clears sooner.'],
        ]],
        ['version' => '6.9.31', 'date' => '2026-12-08', 'title' => 'The balance warning goes away soon after you add funds', 'changes' => [
            ['fixed', 'After you added funds in Sahdev Cloud, the "balance is running low" warning could stay at the top of WHMCS for up to 12 hours. While the warning shows, Sahdev now asks Sahdev Cloud for the balance every few minutes, so the warning goes away soon after the payment.'],
            ['new', 'The balance warning has a Check now button: it asks Sahdev Cloud for the balance at once and updates or removes the warning, without reloading the page.'],
            ['new', 'After Add funds opens Sahdev Cloud in a new tab, coming back to the WHMCS tab checks the balance by itself.'],
            ['improved', 'With enough balance, Sahdev checks the balance and new versions every hour instead of every 3 hours.'],
        ]],
        ['version' => '6.9.30', 'date' => '2026-12-08', 'title' => 'Your own sound for each kind of incident alert', 'changes' => [
            ['new', 'Alert sounds, a new tab in the Incident Center: for a new incident, a server warning, updates, recovered, a request for your help and reminders, choose whether it pops up, its tone and how many times it plays (once, twice, 3 or 5 times, or until you look at WHMCS). Each admin chooses their own; Play lets you hear it first.'],
            ['new', 'Four more tones to choose from: Beacon, Fast pulse, Siren and Soft knock.'],
            ['new', 'The phone app (2.2.9) has the same choices under Settings, Notifications, Incident alerts, with all of its sounds. They also hold while the app is closed: a kind you turned off no longer reaches that phone, and each kind arrives with its own sound.'],
            ['improved', 'The Sound button in the Sahdev menu at the top now has a Sounds link next to it.'],
        ]],
        ['version' => '6.9.29', 'date' => '2026-12-08', 'title' => 'Site Fixes: the first fixes with undo', 'changes' => [
            ['new', 'Site Fixes, a new page under Operations & Automation. Enter the main domain of a hosting service: Sahdev reads the site\'s newest error lines and suggests a fix it can make itself. The first ones: raise the PHP memory limit when the site ran out of memory, give PHP scripts more time when they were stopped for running too long, and switch off a line in .htaccess that the web server rejects. You see exactly what would change before you press Apply.'],
            ['new', 'On the same page you can change the site\'s PHP version, six PHP settings (memory, run time, input time, input variables, upload size and post size) and the redirect to HTTPS. The redirect is not switched on for a site without a valid certificate.'],
            ['new', 'Every change goes the safe way that came with 6.9.27: the old state is saved, the change is read back, and the site is asked how it answers before and after. If the site answers worse, the change is undone by itself. Sahdev now also asks the site once more about five minutes later, and undoes a change that only then turns out bad. Every other change has an Undo button for 48 hours, in the Changes list on the page.'],
            ['new', 'A change that Sahdev could not put back stays at the top of that list until a person decides: put the saved copy back, or close it as it is.'],
            ['improved', 'These changes are made by staff who may change Sahdev settings, and only on servers that passed Test this server. Sahdev changes nothing by itself yet. The customer\'s approval with a PIN comes next.'],
        ]],
        ['version' => '6.9.27', 'date' => '2026-12-08', 'title' => 'Groundwork for fixes with undo: test your servers', 'changes' => [
            ['new', 'Sahdev is learning to fix things inside the customer\'s hosting account, with undo. This release brings the safe way every such fix will work: the file is copied first, the change is read back, the site is checked, a change that makes the site answer worse is undone by itself, and any other change can be undone for 48 hours. After 48 hours the saved copy is deleted.'],
            ['new', 'Test this server, on the Diagnostic Tools page: enter the main domain of a test hosting account, and Sahdev proves on that server that it can change a file and undo it. It writes one small test file in that account, changes it, undoes the change, and removes it. Nothing else is touched and nothing is installed on your server. A server that has not passed gets no changes.'],
            ['new', 'No customer file is changed by this release. The fixes themselves, and the customer\'s approval with a PIN, come next.'],
        ]],
        ['version' => '6.9.26', 'date' => '2026-12-08', 'title' => 'Sahdev can look inside the customer\'s hosting account', 'changes' => [
            ['new', 'For a website, SSL or email question, Sahdev can read the customer\'s own hosting account before the reply is written: the site\'s recent error lines, its error log, its .htaccess, the PHP version, Node apps, the installed certificate and disk use. The reply can then name the real cause, such as "PHP ran out of memory" or "the app cannot find a module", instead of judging the site from outside.'],
            ['new', 'It only reads. Nothing is installed on your server, nothing is changed, and only hosting accounts of the client who wrote in are looked at. Passwords and keys are taken out before the findings are used. For hosting accounts on cPanel servers.'],
            ['new', 'It is off until you switch it on, on the Diagnostic Tools page under "Look inside the customer\'s hosting account". The Try it box there shows what Sahdev finds for one hosted domain, and works while the switch is off.'],
            ['improved', 'A message that says "error 500", "error 503", "internal server error" or "white screen" now counts as a website problem, so the website checks run for it.'],
        ]],
        ['version' => '6.9.25', 'date' => '2026-12-08', 'title' => 'Better incident replies, status page edits in WHMCS, and update times', 'changes' => [
            ['fixed', 'Replies sent to all tickets of an incident now show your full name, not your username, and end with your WHMCS signature, like a reply typed on the ticket. Replies from the phone app and from Autopilot show the full name too.'],
            ['new', 'Reply to all tickets has ready replies to start from: working on it, resolved, and follow the status page, with the link to your status page (to the incident itself once it is published there).'],
            ['new', 'Choose the time customers see on a status page update. Leave it empty for now, or set it when the update happened earlier. The same choice is in the app.'],
            ['improved', 'Changes made on your Sahdev status page now show on the incident here: fixed words or a new time on an update, and a new title, impact, start or end time, servers, or hiding. Staff are alerted when the change is recent.'],
            ['improved', 'Once an incident is on your status page, its title and impact here start from what customers see, so your next update keeps changes made on the status page.'],
            ['fixed', 'Posting an update from WHMCS no longer removes the other servers an item on the status page lists.'],
        ]],
        ['version' => '6.9.24', 'date' => '2026-12-08', 'title' => 'Readable Confirm button in the Dark and Black themes', 'changes' => [
            ['fixed', 'In the Dark and Black themes, the Confirm & Execute button in the Copilot panel showed white text on a light green that was hard to read. It now shows dark text on the theme\'s green.'],
        ]],
        ['version' => '6.9.23', 'date' => '2026-12-08', 'title' => 'Readable Copilot action cards in the White theme', 'changes' => [
            ['fixed', 'In the White theme, the action cards on the Admin Ops Copilot page (the changes Copilot asks you to confirm) showed dark text on a dark background. They now use the White theme colours, like the rest of the page.'],
            ['fixed', 'In the White theme, the Confirm & Execute button in the Copilot panel is a darker green, so its white text is easy to read.'],
        ]],
        ['version' => '6.9.22', 'date' => '2026-12-07', 'title' => 'Servers and your status page on the phone app', 'changes' => [
            ['new', 'The phone app (2.2.7) shows the servers Sahdev watches: how each one is, its problems and warnings, its checks, services and disks. Staff with Incident access can test a server now, pause or resume watching it, change its role and set its place on the status page map.'],
            ['new', 'The phone app shows your Sahdev status page as customers see it, and staff with Incident access can write, update, hide and delete incidents, planned maintenance, notices and announcements from it. Staff who may also change Sahdev settings can turn the page on or off, choose which servers it shows and change its main settings.'],
            ['new', 'The incident settings (reminders, and posting confirmed server incidents on the status page by themselves) can be changed from the phone app too.'],
        ]],
        ['version' => '6.9.21', 'date' => '2026-12-07', 'title' => 'Incident alerts for everything that happens', 'changes' => [
            ['fixed', 'An incident, planned maintenance or notice written on your Sahdev status page now alerts staff in WHMCS and on the phone app, like any other incident. So do updates written there, a change of state, and taking it down. Items more than a day old are added quietly.'],
            ['new', 'Staff with Incident access are alerted when someone leaves an incident (and who leads it now), adds a note, changes its status or posts a status page update. The person who did it is not alerted.'],
            ['new', 'A new incident found from a surge of tickets alerts staff too, also while it waits under Needs review.'],
            ['improved', 'An incident written on the status page that nobody has taken is reminded, like other open incidents.'],
        ]],
        ['version' => '6.9.20', 'date' => '2026-12-07', 'title' => 'Chat and incident alerts you can rely on, in the new Sahdev look', 'changes' => [
            ['fixed', 'With several WHMCS tabs open, an alert now sounds once, from one tab, instead of once in every tab. A new chat message no longer chimes again every few seconds while it is new.'],
            ['fixed', 'A new visitor shows for every staff member who can see live chat. Before, the first person to see it hid it from everyone else.'],
            ['fixed', 'A visitor waiting for staff no longer clears the other pop-ups, and a waiting visitor no longer pings every few seconds while you are already looking at WHMCS. While you are away from WHMCS it rings for the alert time you set, then stays on screen until someone accepts or dismisses it.'],
            ['improved', 'Pop-ups follow the Sahdev look in your chosen theme: a coloured label (red for a waiting visitor, green for a new visitor, orange for a message), the website in small type, and clear buttons. Closing one closes it in your other WHMCS tabs too, and it stays closed when you open another page.'],
            ['improved', 'The browser asks to show desktop alerts only when you press Desktop alerts on a pop-up, not on your first click anywhere. Each alert shows on your desktop once. If your browser blocks sound in a tab, a waiting-visitor pop-up offers Turn on sound.'],
            ['improved', 'Incident alerts in the top bar and the live chat console use the same pop-ups and sounds, so an alert never sounds twice.'],
        ]],
        ['version' => '6.9.19', 'date' => '2026-12-07', 'title' => 'Update the Sahdev Connector from any admin page', 'changes' => [
            ['new', 'When a new Sahdev Connector version is ready, full administrators see a blue banner at the top of every admin page, like the one that asks you to add funds. Update now installs it there in a few seconds, after you confirm. The current version is zipped first, so you can go back.'],
            ['improved', 'The update banner shows under a balance or license warning instead of waiting until that warning is gone. Remind me later hides it for 4 hours, a day or 3 days, without hiding any balance warning.'],
            ['improved', 'Your WHMCS now asks Sahdev Cloud about new versions every 3 hours, so the banner shows the same day a version comes out.'],
            ['improved', 'When this server cannot install updates itself, the banner says why and How to update opens the Updates box with the zip and the steps.'],
        ]],
        ['version' => '6.9.18', 'date' => '2026-12-07', 'title' => 'Monitoring rules: tick servers, test them together, set the rules once', 'changes' => [
            ['improved', 'Operations & Automation > Server & Incident Watch > Monitoring rules starts with your servers. Tick them one by one, all at once, or a whole role with one click, then pick a template and act on all of them together.'],
            ['new', 'Test ticked and combine checks the ticked servers live and lists every service, disk and value they report in one table, with the rules of the template you picked filled in. Nothing is saved and no incident is opened until you save.'],
            ['new', 'Save the table as a new template or into one you already have. Only the rows you changed are saved, and you can apply the template to the tested servers in the same step.'],
            ['improved', 'Templates and templates by role fold away until you open one, so the page is shorter. After you save a rule, the template or server you were editing opens again.'],
        ]],
        ['version' => '6.9.17', 'date' => '2026-12-07', 'title' => 'Close warnings, and keep false alarms off your status page', 'changes' => [
            ['fixed', 'A check set to Ignore on a server kept warning until the next server check, and a check the server no longer reports (for example a service that was renamed) could keep warning for days. Ignore now takes effect at once, and a check that is not reported for a day stops warning.'],
            ['new', 'Operations & Automation > Server & Incident Watch > Warnings tab, and each server under Monitoring rules: an open warning has Resolved and False positive buttons. A closed warning comes back only if the check fails again after it was fine.'],
            ['new', 'A warning can be hidden from your Sahdev status page, and a server incident can be left out of it (in the incident\'s Sahdev status page box). The server then shows as working there.'],
            ['improved', 'A false positive, or a warning or incident you keep off the status page, also has its time so far taken off the status page history, so the uptime shown there stays right.'],
        ]],
        ['version' => '6.9.16', 'date' => '2026-12-07', 'title' => 'Status page: your servers on the map', 'changes' => [
            ['new', 'Operations & Automation > Server & Incident Watch > Servers tab > Polling and roles has a location for each server, such as "Frankfurt, DE". Your Sahdev status page shows it on its globe and map. Pick a city from the list and the map finds it by itself; for any other place, add its latitude and longitude.'],
            ['new', 'A location changed in the Sahdev portal shows here within a few minutes, and one changed here shows there. The newer change wins.'],
        ]],
        ['version' => '6.9.15', 'date' => '2026-12-07', 'title' => 'Sahdev Cloud has a new address: sahdev.app', 'changes' => [
            ['improved', 'Sahdev Cloud moved to sahdev.app. The links from WHMCS to the website and the portal open there, and a new install is set up with the new address.'],
            ['improved', 'Nothing to do on an install that is already connected: the address saved under Connection keeps working.'],
        ]],
        ['version' => '6.9.14', 'date' => '2026-12-05', 'title' => 'Opening Admin Ops Copilot no longer adds an empty thread', 'changes' => [
            ['fixed', 'Each time you opened Admin Ops Copilot or one of its tabs, an empty "Ops Session" was added to Recent Threads. Now a thread is added only when you send its first message, so Recent Threads lists only real conversations. Empty threads from before this update are not removed.'],
            ['fixed', 'After you send the first message of a new thread, refreshing the page keeps you in that thread.'],
        ]],
        ['version' => '6.9.13', 'date' => '2026-12-05', 'title' => 'Usage & ROI, Ticket Insights and live chat readable in every admin theme', 'changes' => [
            ['fixed', 'On Usage & ROI, the numbers, labels and small notes on the summary cards, the coloured action and tool labels and the Live and Draft badges are now easy to read in the light, dark and black Sahdev themes.'],
            ['fixed', 'On Ticket Insights, the urgency labels, the scores, the opened details and the page numbers are now easy to read.'],
            ['fixed', 'On the live chat page (Widget & Customizer), the numbers at the top, the visitor names, the LIVE badge, and the heading and the Services and Tickets counts of the chat transcript panel are now easy to read.'],
            ['fixed', 'Also easier to read: the Ticket Autopilot switches and log, the rows you can open in Maintenance & Cleanup, the thread list and action cards in Admin Ops Copilot, the revenue column in Org Intelligence, and the "Remove" and "Not related" buttons in the Incident Center.'],
            ['fixed', 'With some WHMCS admin themes, the page numbers under long lists were grey on dark and the "Prev" button was faded. They now follow your Sahdev theme.'],
        ]],
        ['version' => '6.9.12', 'date' => '2026-12-05', 'title' => 'A Download zip link when this server cannot update itself', 'changes' => [
            ['improved', 'When your server cannot install updates by itself (no PHP zip extension, no way to check the release signature, or the modules folder is not writable), the Updates card on the Sahdev Cloud page now says why at once. It shows a "Download zip" button for the latest release in Sahdev Cloud and the steps to upload it by hand, instead of an Update button that would only fail.'],
        ]],
        ['version' => '6.9.11', 'date' => '2026-12-05', 'title' => 'A cleaner servers button and balance warnings you can put off', 'changes' => [
            ['improved', 'The incidents and servers button in the WHMCS top bar has a new look that follows your Sahdev light or dark theme. It sits next to the search box instead of inside it, and its colour dot tells you at a glance whether something needs you.'],
            ['fixed', 'The servers button now counts only the servers Sahdev watches. Before, it could say something like "11/5 online".'],
            ['fixed', 'Sahdev Cloud balance and license warnings now show at the top of the page content. With some admin themes they were hidden behind the top bar.'],
            ['new', 'A low balance warning has a "Remind me later" button: hide it for 4 hours, until tomorrow or for 3 days. It comes back after that. When the balance is under $1 or used up, the warning turns red and always shows.'],
            ['fixed', 'The "Appearance saved" message now shows on the page you are on, not inside the top bar button.'],
        ]],
        ['version' => '6.9.10', 'date' => '2026-12-05', 'title' => 'Tables, labels and the Mobile Staff App page readable in every admin theme', 'changes' => [
            ['fixed', 'With some WHMCS admin themes, a table row turned dark when you ticked a box in it or pointed at it, for example on Role Permissions and My Preferences, and its text became hard to read. Rows now keep the colours of your Sahdev theme.'],
            ['fixed', 'On the Mobile Staff App page, the "Open Desktop Console", "Copy" and "Disconnect" buttons, the step numbers, the coloured labels, the expiry timer, the download link and the "Device Paired!" message are now easy to read in the light and dark Sahdev themes.'],
            ['fixed', 'The risk labels on Role Permissions, the visitor count on the Copilot button and the Incident Center button in the server health box on a client\'s services are now easy to read.'],
        ]],
        ['version' => '6.9.9', 'date' => '2026-12-05', 'title' => 'Page titles, labels and buttons readable in every admin theme', 'changes' => [
            ['fixed', 'With some WHMCS admin themes, Sahdev page titles, card titles, form labels and plain buttons such as "Send test push" showed almost white on a light page. They now always use the colours of your Sahdev light or dark theme.'],
        ]],
        ['version' => '6.9.8', 'date' => '2026-12-05', 'title' => 'Updates never show an older version as the latest', 'changes' => [
            ['fixed', 'The Updates card no longer names an older version as "Latest" when this WHMCS already runs a newer one, for example right after a new release, before Sahdev Cloud has picked it up. It now shows your installed version as the latest.'],
        ]],
        ['version' => '6.9.7', 'date' => '2026-12-05', 'title' => 'Staff app: alert choices and invoice lines save again', 'changes' => [
            ['fixed', 'In the staff app, Settings › Notifications loads your ticket departments again and saves which alerts each phone gets. Before, it said "Could not reach WHMCS" there.'],
            ['fixed', 'When you edit a draft invoice in the staff app, changed and new invoice lines are now saved. Before, only removed lines, dates and notes were saved.'],
        ]],
        ['version' => '6.9.6', 'date' => '2026-12-05', 'title' => 'Staff app alerts keep arriving', 'changes' => [
            ['improved', 'Alerts to the staff app now use the newer phone address that app version 2.2.4 and later registers, so they keep arriving when the notification service stops accepting that address the old way. Phones on older app versions get their alerts as before.'],
        ]],
        ['version' => '6.9.5', 'date' => '2026-12-05', 'title' => 'Lighter, safer and always the right version', 'changes' => [
            ['fixed', 'Sahdev Cloud and the Updates card now always see the version you actually run, also right after an update. Before, they could show the previous version until WHMCS finished its own upgrade step.'],
            ['improved', 'The staff app and the live chat widget put less load on your WHMCS database: each refresh does fewer checks and writes.'],
            ['fixed', 'Sites that install Sahdev with git no longer let visitors read its developer notes and technical files.'],
            ['improved', 'When the live chat is shown on other websites and your settings allow any website, visitors there now chat as guests. To keep recognising logged-in clients on your own websites, list those websites by name under Live Chat > External website embed.'],
            ['improved', 'The staff app shows which Sahdev version your WHMCS runs, and says plainly when WHMCS needs an update for a screen to work.'],
        ]],
        ['version' => '6.9.4', 'date' => '2026-12-05', 'title' => 'Updates work on more servers', 'changes' => [
            ['fixed', 'The one-click Update and the license check now work on servers that lack an optional PHP add-on. Before, such servers showed "License unverifiable" and could not install updates. The note goes away at the next license check, or when you click Refresh license.'],
        ]],
        ['version' => '6.9.3', 'date' => '2026-12-05', 'title' => 'A heads-up when an update is ready', 'changes' => [
            ['new', 'When a new Sahdev Connector version is ready, full administrators see a short note at the top of the WHMCS admin area. Its button opens the Updates card with what changed and the one-click update. Problems with the license or balance still show first.'],
        ]],
        ['version' => '6.9.2', 'date' => '2026-12-05', 'title' => 'The staff app: choose your alerts, better sounds, your colors', 'changes' => [
            ['new', 'In the staff app, Settings › Notifications chooses what alerts each phone: requests for a person, chat messages, new visitors, new tickets, client replies, incidents and system problems, and which ticket departments. WHMCS follows these choices for each phone, so alerts stay away even while the app is closed.'],
            ['improved', 'App alerts now play at the phone\'s notification volume, not the media volume, and stay silent in Do Not Disturb and silent mode. Pick one of seven new sounds or the phone\'s own notification sound.'],
            ['new', 'Settings › Colors in the app: keep the Sahdev orange, pick another color or any custom color, or a multi-color look where each tab has its own color.'],
            ['new', 'A short Get started tour the first time the app opens, before pairing.'],
        ]],
        ['version' => '6.9.1', 'date' => '2026-12-05', 'title' => 'Updates with one click, and the staff app updates itself', 'changes' => [
            ['new', 'Workspace > Sahdev Cloud has an Updates card: it shows the version you have, the newest one, and what changed. A full administrator can install the new version with one click, and go back to the previous one if needed. Each update is checked before it is installed, and a backup is kept.'],
            ['new', 'The staff app tells you when a new version is ready, downloads it inside the app and asks Android to install it. Chats and settings stay. Android asks once to allow Sahdev to install its own updates.'],
            ['improved', 'The Mobile Staff App page shows the newest app version and its date, and the Download button always gives that version.'],
            ['fixed', 'Sahdev Cloud now sees which connector version each WHMCS runs.'],
        ]],
        ['version' => '6.9.0', 'date' => '2026-12-05', 'title' => 'Domain renewal watch', 'changes' => [
            ['new', 'Domain Renewal Watch (in the Operations menu) lists domains a client has paid to register, renew or transfer that are not right at the registrar yet, for example because your registrar balance ran out. Sahdev checks every hour, after a 24-hour wait, and looks at WHMCS, the registrar\'s answer and the public domain registry.'],
            ['new', 'Each entry only flags. Mark it Investigate, False positive or Resolved, add a note, and see who changed it and when. If a problem comes back after you marked it resolved, it opens again.'],
            ['new', 'From an entry you can retry the registration or renewal, sync the domain from the registrar, open the domain or invoice, or open a ticket to the client. Nothing is sent to the registrar without your click, and the retry asks first because it uses your registrar balance.'],
            ['new', 'The same list is in the staff app under Domain watch, and in the Sahdev portal. A change made in one place shows in the others.'],
            ['new', 'Each morning at 09:00, staff with Incident access get one phone message with how many domains need a look. Change the hour or turn it off on the Domain Renewal Watch page.'],
        ]],
        ['version' => '6.8.9', 'date' => '2026-12-05', 'title' => 'Security fixes for the staff app, live chat and admin pages', 'changes' => [
            ['fixed', 'Closed several ways another website could act as a signed-in admin, for example replying to a ticket or marking an invoice paid. Nothing changes in how you work.'],
            ['improved', 'Staff who use two-factor sign-in in WHMCS now connect the staff app with the QR code on the Mobile Staff App page. A password alone no longer signs them in.'],
            ['improved', 'After 10 wrong sign-in tries, the staff app waits 15 minutes before it accepts another.'],
            ['improved', 'Live chat guests share a daily limit per network, so one visitor cannot run up your AI use by starting over again and again.'],
            ['improved', 'Admin pages open faster: Sahdev checks its own database setup once after an update instead of on every page.'],
        ]],
        ['version' => '6.8.8', 'date' => '2026-12-05', 'title' => 'Status page: changes from the portal keep arriving', 'changes' => [
            ['fixed', 'If Sahdev Cloud ever stops recognising where WHMCS last stopped reading your status page changes, WHMCS now starts reading again from the beginning on the next run instead of stopping for good. Nothing is added twice.'],
        ]],
        ['version' => '6.8.7', 'date' => '2026-12-05', 'title' => 'Status page: incidents in both directions, hide, planned maintenance', 'changes' => [
            ['new', 'What you write on your Sahdev status page in the Sahdev portal now shows in the Incident Center: incidents, planned maintenance and notices appear there by themselves, marked "From the status page". They send no phone alerts and need nobody to take them on.'],
            ['new', 'Updates you post in the portal on an incident you published from WHMCS appear on that incident\'s timeline here.'],
            ['new', 'Hide an incident from customers without taking it down, and show it again later, from the incident page.'],
            ['new', 'Optional, off by default: in the Incidents tab you can let Sahdev post confirmed server incidents on your status page by itself, with a plain message that names no server, and mark them resolved there when you resolve them here.'],
            ['improved', 'Your status page now shows how fast each server answered its last check.'],
            ['improved', 'Planned maintenance and notices are listed with their time window and are not counted as open incidents.'],
        ]],
        ['version' => '6.8.6', 'date' => '2026-12-05', 'title' => 'The staff app: sign-ins stored safely', 'changes' => [
            ['improved', 'The staff app\'s sign-ins are now stored scrambled (as a one-way hash), so a copy of the WHMCS database no longer lets anyone sign in as your staff. Phones already paired keep working: each is switched over by itself the next time it connects, with no new QR scan.'],
        ]],
        ['version' => '6.8.5', 'date' => '2026-12-05', 'title' => 'The staff app: edit ticket messages, server and registrar under each order item', 'changes' => [
            ['new', 'Each ticket message in the app has an edit button, as on the WHMCS ticket page. It opens the message as WHMCS stores it and saves the new text in WHMCS.'],
            ['improved', 'On a pending order, the server for each new service and the registrar for each new domain are chosen right under the item in the Items list, as on the WHMCS order page.'],
            ['improved', 'Staff chat messages in the app show an Edit button; before, editing was hidden behind a long press.'],
            ['fixed', 'When staff edit or delete a chat message, a visitor with the chat open now sees the change within seconds instead of only after reopening the chat.'],
        ]],
        ['version' => '6.8.4', 'date' => '2026-12-05', 'title' => 'Incident Center: an honest top line', 'changes' => [
            ['fixed', 'The Incident Center no longer says "someone is on each" when nobody joined. It says how many incidents are being handled and how many are recovering, for example "2 open · 2 recovering".'],
            ['fixed', 'On the Overview, "Other open incidents" now reads "Being handled or recovering" instead of claiming someone is on each.'],
        ]],
        ['version' => '6.8.3', 'date' => '2026-12-05', 'title' => 'The staff app: accept orders like in WHMCS, Gravatar pictures', 'changes' => [
            ['new', 'Accepting an order in the app lets you pick the server for each new service and the registrar for each new domain, as on the WHMCS order page, and choose whether to run module create, send to the registrar and send welcome emails.'],
            ['improved', 'Staff and clients who have a Gravatar picture show it in the app instead of their initials.'],
        ]],
        ['version' => '6.8.2', 'date' => '2026-12-04', 'title' => 'Your Sahdev status page, from WHMCS', 'changes' => [
            ['new', 'Each incident page can publish the incident on your Sahdev status page, post updates to it (Investigating, Identified, Monitoring, Resolved) and take down a notice published by mistake. You write every word.'],
            ['new', 'Sahdev keeps the status of each server you poll up to date on your status page. A server stays hidden there until you make it public in the Sahdev portal.'],
            ['improved', 'The incident page says whether your status page is on, which address customers use, and when an incident resolved here is still open for customers.'],
        ]],
        ['version' => '6.8.1', 'date' => '2026-12-04', 'title' => 'The staff app: new tickets like in WHMCS', 'changes' => [
            ['new', 'When you open a ticket from the app, pick its related service or domain from the client\'s own, as on the WHMCS Open New Ticket page.'],
            ['improved', 'The new ticket message has the same formatting buttons as the reply box, keeps its formatting, and ends with your WHMCS signature.'],
            ['fixed', 'When WHMCS does not open a ticket, the app says why.'],
        ]],
        ['version' => '6.8.0', 'date' => '2026-12-04', 'title' => 'A calmer, modern Incident Center', 'changes' => [
            ['improved', 'The Incident Center has a new look in the Sahdev style: one line at the top says how things stand, clear status colours, and the same panels on every tab, in white, dark and black.'],
            ['improved', 'The Overview shows the incidents and the warnings with your servers beside them; each number at the top opens what it counts.'],
            ['improved', 'Each incident page puts what was found, the tickets and the timeline on the left, and who is on it, false positive, telling customers and clean-up on the right.'],
            ['improved', 'Which servers are polled and their roles are set on the Servers tab, without a pop-up. Building a template from servers is folded away on Monitoring rules until you open it.'],
            ['improved', 'The bar for closing or deleting several incidents only shows after you tick one.'],
        ]],
        ['version' => '6.7.4', 'date' => '2026-12-04', 'title' => 'The staff app: invoices in the client\'s currency, View as client', 'changes' => [
            ['fixed', 'Invoices in the app show every amount in the client\'s currency, as WHMCS does: the list, the total, each line, tax, credit, the balance and the payments. So do the client profile and the chat client panel.'],
            ['fixed', '"Owed in this list" adds up each currency on its own instead of mixing them.'],
            ['new', 'On an invoice, Copy client link copies the address WHMCS emails the client, and View as client opens the invoice as the client sees it, as the WHMCS button does. View as client needs the "Allow Login as Client" permission.'],
        ]],
        ['version' => '6.7.3', 'date' => '2026-12-04', 'title' => 'The staff app: the whole ticket page, links everywhere', 'changes' => [
            ['new', 'In the ticket reply box, Insert adds a WHMCS predefined reply (with the client\'s name and email filled in), a knowledge base article link or a saved reply, where you are typing.'],
            ['improved', 'The AI panel on a ticket starts closed, so the ticket comes first. Open it to draft a reply, see or make the ticket summary and the client\'s past tickets, run server checks, score your own reply, or save a reply for next time.'],
            ['new', 'Anything in the app that names a client, ticket, invoice, service, domain or order opens it: order lines, invoice lines, the chat client panel, incident tickets, search results and the dashboard tiles.'],
            ['fixed', 'Leaving a ticket or chat no longer loses what you were writing or what the AI drafted, even if you leave while it is still writing.'],
            ['fixed', 'Replies from the app end with your WHMCS signature, as on the WHMCS ticket page, and keep their formatting.'],
            ['fixed', 'Ticket properties show staff by name instead of "Admin #2", and names with "&" no longer show "&amp;".'],
            ['new', 'Edit more of a client\'s profile from the app: currency, language, tax exempt and the other billing switches, email preferences and custom fields.'],
            ['new', 'Four themes in the app: Light, Dark, AMOLED (pure black for OLED screens) and System, also one tap away in the account sheet, which now shows your WHMCS company name.'],
        ]],
        ['version' => '6.7.2', 'date' => '2026-12-04', 'title' => 'The staff app: AI like in WHMCS, away times, client edits', 'changes' => [
            ['fixed', 'The AI panel on a ticket in the app now works like the WHMCS ticket panel: the same kinds of reply, tones, depth, context switches, AI model and test method.'],
            ['new', 'After a draft, change it in your own words or with a quick choice (shorter, more detail, friendlier) and redraft, or regenerate it. The draft shows its notes, risk and score.'],
            ['fixed', 'In a live chat you have taken over, the suggested reply is written for you to send, as in the WHMCS Live Console.'],
            ['fixed', 'When the AI cannot answer, the app says so. It no longer shows a stand-in reply that the AI did not write.'],
            ['new', 'Go away in the app for 30 minutes, an hour, until tomorrow morning, a time you choose, or until you are back. Your phone gets no team alerts while you are away.'],
            ['new', 'Edit a client\'s profile from the app: name, company, contact details, address, tax ID, status, group, payment method and notes.'],
            ['new', 'On a ticket, tap the client to open their profile, and see or set the related service or domain.'],
            ['improved', 'Phone notifications read in plain words without emoji, show the ticket number and department, and open the right screen, incidents included.'],
            ['fixed', 'Ticket alerts reach only staff in the ticket\'s department, as in WHMCS.'],
            ['fixed', 'Opening a live chat no longer shows "No messages yet" when the conversation is there.'],
        ]],
        ['version' => '6.7.1', 'date' => '2026-12-04', 'title' => 'Clean up old incidents', 'changes' => [
            ['new', 'Tick incidents in a list and close them as false positives, resolve them, or delete them for good, all at once.'],
            ['new', 'Each incident page has a Clean up box: mark a closed incident as a false positive, or delete it.'],
            ['improved', 'The Overview also lists the other open incidents and the warnings, and each number at the top opens what it counts.'],
            ['fixed', 'Incidents from before 6.5 that were being handled with nobody on them now show as needing a person.'],
        ]],
        ['version' => '6.7.0', 'date' => '2026-12-04', 'title' => 'Incident alerts everywhere', 'changes' => [
            ['new', 'The Sahdev button at the top of every WHMCS page shows what needs you, open incidents with who is on them, and warnings. Click "I\'m on it" right there.'],
            ['new', 'Browser alerts: turn them on once and WHMCS shows a notification with a sound for new incidents, warnings and requests for help, even in another tab.'],
            ['new', 'Ready for the next staff app: incidents and alerts on the phone, with the same actions as the Incident Center (join, ask for help, change the status, add notes, manage tickets, close false positives).'],
            ['improved', 'An alert you have seen in WHMCS no longer shows as new in the app, and the other way round.'],
        ]],
        ['version' => '6.6.0', 'date' => '2026-12-04', 'title' => 'More of WHMCS in the staff app', 'changes' => [
            ['new', 'The staff app has a dashboard, a search across clients, tickets, invoices, services, domains and orders, and screens for orders and domains.'],
            ['new', 'Edit a service from the app as on the WHMCS service page: dates, billing cycle, amounts, server, payment method and notes. Server commands run from the app too.'],
            ['new', 'Invoices in the app follow WHMCS 9: edit and publish drafts, reissue or cancel unpaid invoices, record payments with their date and fees, and see each payment and refund.'],
            ['improved', 'The ticket list in the app matches WHMCS: the same views and counts, only your support departments, the oldest reply first, and other ways to sort.'],
            ['improved', 'Replies, notes and ticket changes from the app go through WHMCS as the staff member, so WHMCS emails and the activity log work as usual.'],
            ['improved', 'Every app screen checks the staff member\'s WHMCS role and support departments. Clients, services and invoices can be sorted.'],
            ['fixed', 'Invoices in the app show their line items again.'],
        ]],
        ['version' => '6.5.0', 'date' => '2026-12-04', 'title' => 'Incidents your team handles together', 'changes' => [
            ['new', 'Everyone who handles incidents gets a phone alert when a new incident opens or a server warning starts, and a reminder while nobody has taken it.'],
            ['new', '"I\'m on it": the first person becomes the lead; ask other staff for help, add notes, and see everything on one page per incident.'],
            ['new', 'Customer tickets that report the same server problem are linked automatically, each with how sure the match is. You can add, remove or move tickets.'],
            ['new', 'Close an incident as a false positive and, in the same step, ignore that check or raise its limit on that server.'],
            ['new', 'Publish an incident to the WHMCS status page or as an announcement; the status page entry follows the incident.'],
            ['new', 'Tickets that belong to an incident show it at the top, with a button to draft a reply about it.'],
            ['improved', 'The Incident Center is split into Overview, Incidents, Warnings, Servers and Monitoring rules.'],
        ]],
        ['version' => '6.4.4', 'date' => '2026-12-04', 'title' => 'A new Help page', 'changes' => [
            ['improved', 'Help is rebuilt: step-by-step guides, a searchable FAQ, a plain-language glossary and this list of changes.'],
            ['improved', 'Help shows the current Sahdev logo and the version you are running.'],
        ]],
        ['version' => '6.4.3', 'date' => '2026-12-04', 'title' => 'Build a monitoring template from your servers', 'changes' => [
            ['new', 'Pick servers, or a whole role, to see every check they report. Decide what each check should do and save it as a new template.'],
        ]],
        ['version' => '6.4.2', 'date' => '2026-12-04', 'title' => 'Server checks sign in reliably', 'changes' => [
            ['fixed', 'Server checks now use the server login already saved in WHMCS the same way WHMCS does, so they no longer fail on some servers.'],
        ]],
        ['version' => '6.4.1', 'date' => '2026-12-04', 'title' => 'Monitoring fixes', 'changes' => [
            ['fixed', 'Monitoring settings save correctly.'],
            ['fixed', 'CPU and memory readings are shown correctly.'],
            ['fixed', 'Server sign-in for checks is tried in the right order.'],
        ]],
        ['version' => '6.4.0', 'date' => '2026-12-04', 'title' => 'Monitoring templates and Test now', 'changes' => [
            ['new', 'Templates by server role: give web, mail or database servers their own checks.'],
            ['new', 'Add your own checks, and use Test now to see a result straight away.'],
            ['improved', 'Each check says where its data comes from, so you know how far to trust it.'],
        ]],
        ['version' => '6.3.0', 'date' => '2026-12-04', 'title' => 'Monitoring rules', 'changes' => [
            ['new', 'Monitoring rules decide when a server check problem becomes an incident.'],
        ]],
        ['version' => '6.2.3', 'date' => '2026-12-04', 'title' => 'Dismissed incidents stay dismissed', 'changes' => [
            ['fixed', 'An incident you dismiss no longer comes back.'],
            ['fixed', 'Incidents raised by older rules were cleared.'],
        ]],
        ['version' => '6.2.2', 'date' => '2026-12-04', 'title' => 'Server problems get their own incident', 'changes' => [
            ['fixed', 'A problem found by a server check opens its own incident instead of joining an unrelated one.'],
        ]],
        ['version' => '6.2.1', 'date' => '2026-12-04', 'title' => 'Possible incidents', 'changes' => [
            ['new', 'Possible incidents: likely problems wait for a person to confirm them.'],
            ['new', 'Staff choose whether the AI may mention an incident in its replies.'],
        ]],
        ['version' => '6.2.0', 'date' => '2026-12-04', 'title' => 'Fewer false alarms', 'changes' => [
            ['improved', 'The Incident Center raises fewer false alarms.'],
        ]],
        ['version' => '6.1.3', 'date' => '2026-12-04', 'title' => 'Domain endings from Sahdev Cloud', 'changes' => [
            ['improved', 'The list of domain endings used to spot domains in a message now comes from Sahdev Cloud, where you can edit it.'],
        ]],
        ['version' => '6.1.2', 'date' => '2026-12-04', 'title' => 'Better domain spotting', 'changes' => [
            ['fixed', 'Two words joined by a full stop, like "emails.also", are no longer read as a domain.'],
        ]],
        ['version' => '6.1.1', 'date' => '2026-12-04', 'title' => 'Domains that do not exist', 'changes' => [
            ['fixed', 'When a checked domain does not exist, this is now reported as a finding.'],
        ]],
        ['version' => '6.1.0', 'date' => '2026-12-04', 'title' => 'Incident Center', 'changes' => [
            ['new', 'Incident Center: see an outage with every ticket it affects, mark it as being worked on, and send one update to all of them.'],
            ['new', 'Quiet incidents move to Monitoring and then close on their own.'],
        ]],
        ['version' => '6.0.11', 'date' => '2026-12-04', 'title' => 'Ticket panel appearance', 'changes' => [
            ['fixed', 'The white, dark and black buttons on the ticket panel work again.'],
        ]],
        ['version' => '6.0.10', 'date' => '2026-12-04', 'title' => 'Email problems recognised', 'changes' => [
            ['fixed', '"Emails" and "e-mail" are now recognised as email problems, so the right checks run.'],
        ]],
        ['version' => '6.0.9', 'date' => '2026-12-03', 'title' => 'Smarter diagnostic checks', 'changes' => [
            ['improved', 'Sahdev Cloud chooses which checks to run for each ticket.'],
            ['improved', 'Better at picking the right domain or address from a message.'],
        ]],
        ['version' => '6.0.8', 'date' => '2026-12-03', 'title' => 'Safer Autopilot', 'changes' => [
            ['fixed', 'Only one background run at a time, and Autopilot checks the ticket again just before it replies.'],
        ]],
        ['version' => '6.0.7', 'date' => '2026-12-03', 'title' => 'Clearer Autopilot statuses', 'changes' => [
            ['improved', 'Autopilot statuses are easier to read and match what Sahdev Cloud shows.'],
        ]],
        ['version' => '6.0.6', 'date' => '2026-12-03', 'title' => 'Ticket status after Autopilot', 'changes' => [
            ['new', 'Choose which status a ticket gets after Autopilot replies.'],
        ]],
        ['version' => '6.0.5', 'date' => '2026-12-03', 'title' => 'Autopilot hand-over', 'changes' => [
            ['new', 'Autopilot can hand a ticket to staff, and you can stop it on a ticket.'],
        ]],
        ['version' => '6.0.4', 'date' => '2026-12-03', 'title' => 'Tidier Cloud menu', 'changes' => [
            ['improved', 'The Sahdev Cloud menu is split by topic.'],
            ['fixed', 'Autopilot stays in draft mode when that setting is missing.'],
        ]],
        ['version' => '6.0.3', 'date' => '2026-12-02', 'title' => 'A modern look', 'changes' => [
            ['new', 'A new look for settings, live chat, the ticket panel and the ticket list.'],
            ['improved', 'Live chat is faster and more reliable.'],
        ]],
        ['version' => '6.0.2', 'date' => '2026-12-02', 'title' => 'Faster-feeling chat', 'changes' => [
            ['improved', 'Visitors are told when an answer takes more than a few seconds.'],
            ['improved', 'Website sources are managed in Sahdev Cloud.'],
        ]],
        ['version' => '6.0.1', 'date' => '2026-12-02', 'title' => 'Runbook in Sahdev Cloud', 'changes' => [
            ['improved', 'The runbook and updates are managed in Sahdev Cloud.'],
        ]],
        ['version' => '6.0.0', 'date' => '2026-12-02', 'title' => 'Sahdev Cloud', 'changes' => [
            ['new', 'AI now runs on Sahdev Cloud. Tickets, chats and settings stay in your WHMCS.'],
            ['new', 'Choose AI models from the Sahdev Cloud library; usage and credits are shown there.'],
        ]],
    ];

    /** Releases before 6.0, summarised. */
    const EARLIER = [
        '5.x' => 'Shared diagnostic checks for tickets and live chat, with more control over when they run.',
        '4.x' => 'The mobile staff app with ringing alerts, client names in notifications, and in-app help.',
        '3.x' => 'Diagnostic tools, server and incident watch, and background ticket insights.',
        '2.x' => 'Account context for the AI, removal of sensitive data, and mood and urgency scores.',
    ];
}
