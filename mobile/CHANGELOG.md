# Sahdev staff app: what's new

Each new `version:` in pubspec.yaml gets a section here first (newest on top). When it reaches main, the build
publishes it as release `app-v<version>` with this text, and Sahdev Cloud offers it to every phone.

## 2.2.45

- Improved: every menu opens about twice as fast, with a light tick, and pages change in a third less time.
- Improved: screens no longer fade in a second time after they open or while you scroll, so lists feel direct.
- Improved: sheets, the "/" replies, pictures waiting to be sent and the Sahdev AI card on a ticket open and close smoothly instead of jumping.
- New: messages rise into the conversation, photos fade in, dialogs settle into place, and the Sahdev orb gives under your finger.
- Improved: more screens show the outline of what is loading instead of a spinner.
- All of it is skipped or shortened when your phone is set to less motion.

## 2.2.44

- Fixed: the keyboard stays open when you type "/" for a canned reply in a live chat, and after you pick one.
- Improved: "Changes" and "AI changes" are now one list, "Changes": what staff, fix chat and Sahdev AI changed, newest first, with Undo while it is possible.
- Improved: the name in Copilot has room. Conversations, Read replies aloud and Voice and language moved to the three-dot menu.
- New: send pictures from the phone in a live chat, with a ticket reply or private note, and to Copilot. Take a photo or pick up to 3 from the gallery. Needs connector 6.10.92.
- New: pictures attached to a ticket show in the conversation. Tap one to open it large. Needs connector 6.10.92.
- New: send and see photos in Sahdev Chat conversations.

## 2.2.43

- Fixed: the incident card (widget) on your home screen and the Incidents screen said "All clear" while Sahdev could not read one of your servers. The card now turns yellow and says how many servers are not watched; the Incidents screen says the same and points you to its Servers tab. Needs connector 6.10.89.

## 2.2.42

- New: a picture a visitor or a colleague sent in a live chat shows in the conversation. Tap it to open it large and zoom. Needs connector 6.10.88.

## 2.2.41

- New: a "Business" screen in the More menu: your income, what changed, and the money and clients to act on, with charts and tables made for a phone. Needs connector 6.10.30 and the "View Business reports" permission; most tabs need the "Business reports" add-on.
- New: mark a finding Done or Not a problem, and have Sahdev draft a message to copy into your own email or ticket. Nothing is sent for you.
- New: ask a question in plain words on the Ask tab and read the answer at the top of the page.
- New: an optional "Morning business brief" notification; tap it to open today's brief. Switch it on in the Business settings in WHMCS.

## 2.2.40

- New: the Memory tab of a ticket also shows what Sahdev remembers about the client: their type and mood, how they like to be answered, their business, people, habits and open promises. Needs connector 6.10.16, AI Context Engine 4 and the "Client Memory" permission.

## 2.2.39

- New: ban or suspend a live chat visitor with the block button at the top of a chat: for 1 hour, 1 day, 7 days or for good. They can no longer chat from that browser, IP address or client account, and the chat closes. "Lift a ban" in the same list undoes it. Needs Sahdev 6.10.14 on your WHMCS.

## 2.2.38

- Improved: Sahdev Chat updates the moment something happens while the app is open: a new visitor message, a chat handed to a person, or a reply from a teammate shows up at once instead of a few seconds later.
- When the connection for instant updates is not available, the app keeps checking every few seconds as before. In the background, notifications work as before.

## 2.2.37

- New: Sahdev Chat. If your team answers the chat bubble on your website through Sahdev Chat, pair the app with it: in the Sahdev Cloud portal open Sahdev Chat › Staff app and scan the code. You can keep your WHMCS pairing too and switch between the two.
- See every website chat with its status (AI answering, waiting for a person, with a person, closed), open one, reply, take it over from the AI, hand it back, or close it.
- A notification tells you when a visitor is waiting for a person. It never shows what the visitor wrote; tap it to open the chat.

## 2.2.36

- Copilot is now called Sahdev, your AI engineer: on the bottom bar button, the screen title, the message box and the mic.
- New: choose Sahdev's voice. Tap the talking-person button at the top of the Sahdev screen: pick the language it listens and reads in, and a voice, sorted into female, male and other voices. Tap the play button beside a voice to hear it first. Your choice is kept.
- The voices are the ones on your phone. To add more, open Android Settings › Text-to-speech and download voices there.
- The orb now has the same colourful Siri-style look as the live chat widget, and it still swells with your voice while you talk.

## 2.2.35

- New: MCP connectors (More > MCP connectors). Choose which WHMCS servers Sahdev AI may work in, Safe (looks only) or Full (may change things), which staff roles may use each one, and a block template. The switches, how long an account's key lives and the block templates are there too: the same settings as in WHMCS and Sahdev Cloud. Needs connector 6.9.88.
- New: AI changes (More > AI changes). What Sahdev AI changed through MCP in the last 48 hours, with Undo and Redo.
- Improved: in the fix chat, a step the AI proposes through MCP shows what it will do and its inputs, marked "Through MCP". Only staff can apply it.
- Fixed: fix cards show what they change (they showed empty "Now" and "Change to" lines), and "Ask the customer" shows only on fixes the customer may approve.

## 2.2.34

- New: talk to Copilot. Tap the mic beside the message box and speak; your words appear in the box, and a short pause sends them. Tap the mic again to stop.
- New: when you ask by voice, Copilot reads its answer aloud in your phone's own voice. Tables and cards stay on screen. Tap the speaker at the top to have every answer read aloud; tap the orb to stop it speaking.
- The microphone is only on while you have tapped it. Suggested changes still need your tap to run, and passwords are never spoken.
- Free and on your phone: it uses your phone's own speech services (Google speech services on most Android phones).

## 2.2.33

- New: Copilot in the app. Tap the glowing orb in the bottom bar. It is the same Copilot as in WHMCS, with the same conversations, records and suggested changes. Needs Sahdev 6.9.85 or later on your WHMCS.
- New: answers keep their formatting, tables included. Suggested changes show what changes; confirm them in the app and roll them back if needed.
- New: what you type is kept, even if you close the app, until you send it or tap × to discard it. Your last conversation opens where you left it; earlier ones are under Conversations.
- Improved: New ticket is now the + at the top of the Tickets tab.

## 2.2.32

- Improved: New ticket is now a + button in the bottom bar, on every tab, so it never covers the list.
- Improved: search sits in the top panel on every tab, Chats included, and the panel grows smoothly when search opens.
- Fixed: the last row of each list scrolls clear of the bottom bar.
- Fixed: when you tap search, messages such as "No client matches" stay below the search bar instead of sliding up under it.
- Improved: menus and sheets open smoothly (the profile menu lagged), and a theme change in the profile menu recolours it at once.

## 2.2.31

- Improved: frosted glass now reaches the top. On Chats, Tickets, Clients, Services and Invoices the title, search and filters are one see-through panel, and the list scrolls under it. The glass is more see-through.
- Fixed: the New ticket button no longer hides behind the bottom bar. It is smaller, and it steps aside while you type.
- Improved: the app asks the phone for its fastest screen refresh rate (120 Hz on phones that have it), so scrolling is smoother. A higher rate uses a little more battery.
- Improved: smoother motion. Pages open with a soft fade and slide, switching tabs fades the new tab in, lists and panels glide in as they load, filter chips change colour smoothly and alert counts pop when they change.
- Improved: empty screens ("All caught up", "No clients here") have a softer, clearer picture.
- The motion follows the phone setting to remove animations.

## 2.2.30

- Fixed: an app update that stalls now stops with a message instead of hanging, and a failed install says so.
- Fixed: a reply sent on a slow connection is not sent twice.
- Fixed: full-screen alerts work on newer Android phones.

## 2.2.29

- New: frosted glass. The bottom bar and pop-up sheets are see-through, so the list shows softly behind them. Turn it off in Settings › Frosted glass. It also turns off by itself when the phone is set to remove animations or use high contrast.

## 2.2.28

- Improved: Settings › Notifications is simpler. Each kind of alert has one row that says what it does now (for example "Rings for 30 s · Siren" or "New tickets and replies · 4 of 6 departments"). Tap a row to change everything about that alert in one place: on or off, sound, how it plays, departments and vibration. Groups: Live chat, Tickets, Incidents and Other.

## 2.2.27

- New: Settings › Notifications › "Show Send draft button". When Autopilot writes a draft, the alert has Send draft and Open. Send draft asks you to unlock (and for your fingerprint, if the app lock is on), then waits 10 seconds with Undo before the reply goes out. If the ticket changed since the draft, nothing is sent and the alert says "Ticket changed, open to review". Needs Sahdev 6.9.78 on WHMCS.
- New: Settings › Notifications › "Hide details on lock screen". Notifications show only what kind of alert it is, such as "New ticket". Open Sahdev to read it. Needs Sahdev 6.9.78 on WHMCS for alerts sent from WHMCS.

## 2.2.26

- New: home-screen widgets. Long-press your home screen, choose Widgets, then Sahdev: Tickets (open, yours and the oldest wait), Incident (red while an incident is open, All clear otherwise), On duty (tap to switch between on duty and away), Live chats (waiting for a person and the longest wait), My week (solved and your average first reply) and Quick actions (new ticket, search, QR scan). They refresh with alerts and pushes and at least every 15 minutes, and each says when it was last updated. Needs Sahdev 6.9.77 on WHMCS.
- Numbers only: no client names or ticket subjects on the home screen. While the app lock is on, the incident name is left out and On duty opens the app instead. Settings › Home-screen widgets › "Hide numbers on widgets" hides every number. Signing out clears the widgets.

## 2.2.25

- New: Settings › Offline mode (off until you turn it on). Keeps your last 50 or 100 tickets, plus the ones flagged to you, encrypted on this phone, and syncs about every 15 minutes, or only on Wi-Fi if you choose. Without a connection, Tickets and each ticket show the saved copy under an "Offline" banner. "Last synced" and Sync now are on the same screen.
- New: a reply or note written without a connection waits as "Waiting to send" on the ticket and goes out in order when the connection is back. If someone replied first, or the ticket was closed or merged, it is saved as a private note instead of reaching the client, and you get a notification. Signing out or turning the mode off removes everything saved. Needs Sahdev 6.9.76 on WHMCS.

## 2.2.24

- New: Dashboard › "Your week". Your own replies, tickets solved, fastest fix, average first reply, how many customers said thank you, and late-night replies and alerts, for this week and the three before. Only you see it, and there is no ranking. It also shows how much time Sahdev saved your team this month. Needs Sahdev 6.9.75 on WHMCS.
- New: Dashboard › "Top problems last week". The five topics customers opened the most tickets about, with the week before, example tickets and what to do next. Needs Sahdev 6.9.75 on WHMCS.

## 2.2.23

- Fixed: "Ring again if nobody answers" now sits under Settings › Notifications › Incident alerts and is for incidents only: a new incident, a server warning or a colleague asking for your help. A chat visitor asking for a person rings once again.
- New: when your phone is in Do Not Disturb or silent, incident alerts stay quiet, except a colleague asking for your help on an incident, which still rings (at alarm volume).

## 2.2.22

- New: Settings › Security › "Lock with fingerprint". Sahdev asks for your fingerprint, face or phone PIN when it opens and when you come back after the time you choose (right away, 1, 5 or 15 minutes). While it is on, tickets are hidden in the recent-apps screen and screenshots are blocked. Alerts still ring while the app is locked. Off until you turn it on; signing out turns it off.

## 2.2.21

- New: Settings › Notifications › "Ring again if nobody answers". When someone asks for a person, or a new incident, server warning or colleague's help request comes in, and you don't open it, the alert plays again: 2 rounds, 2 minutes apart, unless you choose otherwise (Off, 2 or 3 rounds; 1, 2 or 5 minutes apart). It stops once you open or swipe away the alert.

## 2.2.20

- New: a Memory tab in the ticket's Sahdev AI panel shows what Sahdev remembers about the customer's other tickets and live chats, with dates. Needs Sahdev 6.9.67 on WHMCS with Context Engine 2 on.

## 2.2.19

- New: assign a ticket from the reply box. Next to "Then Answered", pick a teammate or Nobody; the change saves at once. The ticket's header says who it is assigned to.
- New: ticket statuses use the colours set in WHMCS, in the list, the header and the status menu. The app remembers them and updates them only when WHMCS adds a status or changes a colour.
- New: the ticket list shows the AI insight from the WHMCS ticket list: sentiment, high urgency, a short summary and who the ticket is assigned to. Tap the summary (or press and hold the ticket) for the client's tone, staff replies and tags. Needs Sahdev 6.9.62 on WHMCS.
- Improved: live chat messages show their formatting: bold, italics, lists, code and links.

## 2.2.18

- Fixed: Ticket AI drafts no longer show the AI's raw output (lines such as "SCORE" and "REPLY_NOTES") or only the word "Array". Works with any Sahdev version; Sahdev 6.9.61 on WHMCS also rewrites drafts saved with that problem.
- Fixed: the "Read the whole ticket" switch under Redraft now shows its name and description.

## 2.2.17

- New: Fix chat, in the menu. Type a site or a problem, and Sahdev looks inside the customer's hosting account and suggests fixes. Each fix shows what is there now and what it becomes. Press Apply to make the change, or Ask the customer to send it to their ticket or live chat for approval. A fix that cannot be undone says so before you apply it.
- New: Changes. Every change Sahdev made in a customer's hosting account, who made it and when, with Undo while it can still be undone. Everyone on your team sees the same list.
- New alert under Settings, Notifications: Changes to hosting accounts. Tapping it opens Changes for that site.
- Needs Sahdev connector 6.9.47 or newer on WHMCS.

## 2.2.16

- Ticket AI: Redraft now follows what you ask. With Sahdev 6.9.56 on WHMCS, your request always reaches Sahdev, and a corrected fact (a domain, a name, a date, an amount) is used everywhere in the reply.
- New switch under Redraft: Read the whole ticket. Off is faster: Sahdev reads the client's newest message, and reads the whole ticket by itself when you ask about what the client said, a date, an amount or an invoice number.

## 2.2.14

- Nothing you type is lost any more when you go back, switch screens or Android closes the app: the ticket reply (and whether it is a private note), chat replies, a new ticket, a client note, what you ask Sahdev in the ticket AI panel, and edits of ticket messages all come back where you left them.
- Erasing the text, sending it or creating the ticket removes it. Drafts belong to the WHMCS and staff account that wrote them, and signing out removes them from the phone.

## 2.2.12

- Ticket AI: refining the draft now looks like the WHMCS ticket panel. Under the draft you always see your requests so far, the suggestions, a box for what should change and Redraft, with "Messages Sahdev reads" below. No need to open Change draft first.
- Words Sahdev marks as bold show in bold, not between asterisks.
- With Sahdev 6.9.46 on WHMCS, a Redraft rewrites only the reply and takes a few seconds, and Sahdev carries out every request in full, including a guide or a promise you ask it to add.

## 2.2.11

- Ticket AI: Sahdev's draft now shows paragraph by paragraph. Tap the pencil to edit one, or the cross to remove it (an old detail, the greeting, a guide); Undo brings it back. "Use this reply" inserts your edited version.
- Change draft now works in rounds: say what should change or pick a suggestion such as "Warmer greeting", "Remove old context" or "Drop the step-by-step guide". Sahdev rewrites your edited draft with the whole ticket in view and keeps your earlier requests. Regenerate starts afresh.
- "Messages Sahdev reads", under Change draft, lists the ticket's replies. Untick old or misleading ones and Sahdev leaves them out of every draft for that ticket.
- Needs Sahdev 6.9.44 on WHMCS. With an older Sahdev, Change draft works as before.

## 2.2.9

- Incident alerts: under Settings, Notifications, each kind of incident alert has its own choices: new incident, server warning, updates, recovered, someone asks for your help, and reminders. Turn one off, pick its sound, and choose how many times it beeps: once, 2, 3 or 5 times, or until you open it. Play lets you hear it first.
- The extra beeps stop as soon as you open the alert or swipe it away. Like every alert, they stay silent in silent mode and Do Not Disturb.
- Needs Sahdev 6.9.30 on WHMCS for these choices to hold while the app is closed.

## 2.2.8

- Status page: choose the time customers see on an update, when it happened earlier than you post it. It is on Post an update and on the first update of a new item. Fix an update now changes its words or its time (needs Sahdev 6.9.25 on WHMCS).

## 2.2.7

- Incidents has a new look, with tabs: Overview, Servers, Status page and Settings.
- New: Servers. Every server Sahdev watches, problems first, with its checks, services and disks. Test a server now, pause or resume watching it, change its role, and set where it is on your status page map (needs Sahdev 6.9.22 on WHMCS).
- New: Status page. Your Sahdev status page as customers see it, with the top line, every service and its uptime, and what is open. Write an incident, planned maintenance, notice or announcement, post updates, fix an update's words, hide, show or delete it. Choose which services customers see and what they are called (needs Sahdev 6.9.22 on WHMCS and the Status page in your Sahdev plan).
- New: Tools. The free Sahdev checks, right in the app: DNS, WHOIS, domain age, email security, blocklists, SSL, headers, redirects, ping, IP location and more, with a clear answer at the top of each result.

## 2.2.6

- Sahdev has a new address, sahdev.app. The app now looks for its updates there, and the privacy link opens there.

## 2.2.5

- New: Settings › App version. It shows the version on this phone. Tap it to ask Sahdev Cloud for a newer one. When there is one, Update downloads it inside the app, checks the file, and Android asks you to confirm the install. Your chats and settings stay.
- The "Version … is ready" note at the top now asks Sahdev Cloud itself. It looks when the app starts and again when you come back to the app after six hours, so a new version shows up the same day.

## 2.2.4

- Safer sign-in: the key that keeps this phone signed in to your WHMCS now sits in Android's secure key store, not in the app's ordinary settings. Phones already signed in stay signed in.
- Push alerts now reach this phone through Firebase's new kind of address. The app switches over by itself on first start and tells your WHMCS to forget the old address, so no alert arrives twice.

## 2.2.3

- Help and privacy now shows which Sahdev version your WHMCS runs, next to the app version (needs Sahdev 6.9.5 on WHMCS).
- When the Sahdev on your WHMCS is too old for this app, a short note at the top says so and how to update it, instead of screens failing one by one.
- Safer updates: the downloaded update file always stays in the app's own update folder.

## 2.2.2

- New: Settings › Notifications. Choose what alerts this phone: requests for a person, chat messages, new visitors, new tickets, client replies, incidents and system problems, and which ticket departments. Your WHMCS follows these choices too, so turned-off alerts stay away even while the app is closed (needs Sahdev 6.9.2 on WHMCS).
- Alert sounds now follow your notification volume, not the media volume, and stay quiet in Do Not Disturb and silent mode. Seven new sounds, or your phone's own.
- New: Settings › Colors. Keep the Sahdev orange, pick another color or any custom color, or a multi-color look where each tab has its own color.
- New: a short Get started tour the first time the app opens.

## 2.2.1

- New: the app tells you when a new version is ready. Tap Update: it downloads inside the app, is checked, and Android asks you to confirm. Your chats and settings stay.
- The first time, Android asks you to allow Sahdev to install its own updates.
