@extends('layouts.app')

@section('title', 'Privacy Policy — ExploreDVO')

@section('content')
<div class="dash-shell">
    <div class="dash-header">
        <div class="container">
            <div>
                <h1>Privacy Policy</h1>
                <div class="sub">Last updated {{ \Illuminate\Support\Carbon::parse('2026-11-19')->format('F j, Y') }} &middot; what ExploreDVO collects, why, how long it is kept, and how to reach us about it.</div>
            </div>
        </div>
    </div>

    <div class="dash-body">
        <div class="container" style="max-width:820px;">

            <div class="panel">
                <div class="panel-body legal-content">
                    <p>ExploreDVO is a tourism information platform built for the Department of Tourism
                        Region XI (DOT Region XI). This policy describes, plainly and specifically, what
                        information the platform collects from each type of person who uses it, why, how
                        long it is kept, and what you can do about it. It replaces any blanket "no personal
                        data collected" claim that used to appear in the site footer &mdash; that line was
                        inaccurate for the optional health/accessibility information travelers can choose to
                        share, and for the establishment-partner accounts described below.</p>
                </div>
            </div>

            <div class="panel">
                <div class="panel-head"><div><h2>1. Travelers planning a trip</h2></div></div>
                <div class="panel-body legal-content">
                    <p><strong>No account is needed.</strong> You do not register, log in, or give us your
                        name or email to plan a trip, browse listings, save places, check in with a QR
                        code, or use the chatbot.</p>
                    <p>What is collected instead:</p>
                    <ul>
                        <li><strong>Trip preferences</strong> &mdash; travel dates, budget, travel type,
                            accommodation preference, interests, and an optional starting location (rounded
                            to roughly 100&nbsp;metres, never your exact position), together with the
                            itinerary built from them. None of this is linked to your name.</li>
                        <li><strong>Health or accessibility information (optional)</strong> &mdash; if you
                            choose to answer the accessibility questions in the trip planner, that
                            information is saved so the recommendation engine can favor suitable
                            destinations, put strenuous places last and plan lighter days where that helps. It is only ever attached to that one trip plan, never to an
                            identity, and is only collected if you give consent on that screen. It is
                            deleted together with the trip plan, or at once if you keep the plan with a
                            private link (see &ldquo;Keeping a plan with a private link&rdquo; below).</li>
                        <li><strong>Food restrictions (optional)</strong> &mdash; if you tick halal, vegan or vegetarian,
                            or type an allergy or other food restriction in your own words, it is saved with that one
                            trip plan so meals are chosen at restaurants that do not go against it, and so the plan can say
                            when a restaurant's ability to meet it could not be verified. Your words are read by the site
                            itself and are not sent to any outside service. It is never attached to an identity and is
                            deleted with the trip plan, like the health and accessibility answers above.</li>
                        <li><strong>An anonymous browser token</strong> &mdash; a random identifier stored in
                            a cookie on your device for up to one year, used only to (a) stop the same
                            visitor's QR check-in from being counted twice in one day at the same place,
                            (b) keep your saved places attached to your own browser, and (c) attach a
                            review you post to your own browser. It is not derived from your device, IP
                            address, or any personal detail, and is never linked to a name. Clearing your
                            browser's cookies discards it.</li>
                        <li><strong>A private link (only if you choose to keep a plan)</strong> &mdash; a long
                            random secret that opens that one plan. We store only a one-way hash of it, never the
                            secret itself, together with the plan and the date it was kept and last opened. It is
                            not linked to your name, email, browser token or exit survey.</li>
                        <li><strong>Chatbot questions</strong> &mdash; your messages to the assistant are
                            logged to improve its answers, but carry no browser token, cookie, or other link
                            back to you. @if (filled(config('services.groq.key')))
                            To help word its answers, the assistant also sends the text of your question
                            (and nothing else about you: no browser token, name or location) to an outside
                            AI service, Groq, whose servers are outside the Philippines. Questions about one
                            named place are answered from our own data and are not sent. @else
                            Today the assistant answers using the site's own rules and does not
                            send your question to any outside service; if that ever changes, this policy
                            will be updated to say so. @endif Do not type personal details into the chat.</li>
                        <li><strong>Exit survey responses (optional)</strong> &mdash; the survey is
                            anonymous and asks for no name or email. Your answers (places visited, ratings,
                            spending, where you came from) are not linked to your browser token or to any
                            account. They may be connected to the trip plan you made in the same browser
                            session, so DOT Region XI can compare what was planned with what was visited;
                            that connection carries no name or contact detail.</li>
                        <li><strong>Routine server records</strong> &mdash; like any website, our web server
                            records the IP address, time, page requested and browser type of each request.
                            These records are used to keep the site secure and to slow down abuse (for
                            example, too many sign-in attempts), and are deleted automatically after about
                            14&nbsp;days.</li>
                    </ul>
                    @if (\App\Support\Features::tripLocation())
                        <p data-origin-privacy><strong>Where you travel from:</strong> if you say
                            where you are traveling from (a country, a province and a city or municipality),
                            the answer is kept in two separate ways. With
                            your trip plan it is deleted or cleared automatically together with the rest of the
                            plan after 30&nbsp;days. Separately, we keep an <strong>anonymous count</strong> for
                            tourism statistics: only the date, your country, your province (for the Philippines)
                            and your city or municipality, as a number in a table. We do not keep your name,
                            browser, IP address, trip, the time of day or your pick-up place with that count, and
                            it cannot be traced back to you or to your trip. DOT Region XI sees these counts only
                            as totals, and a group of fewer than 5 visitors is never shown on its own. We never
                            ask for your home address, and this question does not use your position.</p>
                    @endif
                    <p><strong>How long this is kept:</strong></p>
                    <ul>
                        <li>Anonymous trip plans, the preferences they were built from, and any
                            health or accessibility answers: <strong>deleted automatically 30&nbsp;days
                            after the plan was made</strong>. If an exit survey is still connected to a
                            plan, the plan's personal details (accessibility notes and starting point) are
                            cleared instead, and the survey answers stay for statistics.</li>
                        <li>Chatbot questions: <strong>deleted automatically after 30&nbsp;days</strong>.</li>
                        @if (\App\Support\Features::tripLocation())
                            <li data-origin-counts-kept>Anonymous &ldquo;where you travel from&rdquo; counts (the date, a country, a
                                province, a city and a number, with nothing that identifies a person or a trip):
                                <strong>kept</strong>, because DOT Region XI uses them for tourism statistics.</li>
                        @endif
                        <li>QR check-ins, reviews, saved places and exit survey answers: kept, because DOT
                            Region XI uses them for visit counts and tourism statistics. They are linked
                            only to the random browser token (or to nothing), never to a name.</li>
                        <li>A plan you keep with a private link: <strong>deleted automatically
                            {{ (int) config('privacy.kept_retention_days', 90) }}&nbsp;days after it was last
                            opened</strong>, instead of after 30&nbsp;days. Opening it with its link starts
                            the count again.</li>
                        <li>Backups: our nightly backups are kept for 14&nbsp;days, so a record we have
                            deleted can still sit in a backup for up to that long before it disappears.</li>
                    </ul>
                    <p>Because anonymous records carry no name, email or other identifier, we cannot tell
                        which record is yours; this is why they are removed on a schedule and not on
                        individual request.</p>
                    <p><strong>Keeping a plan with a private link:</strong> ExploreDVO has no traveler
                        accounts, no passwords and no sign-in. If you want a plan to survive past your browser
                        session, you can ask for a private link on the itinerary page. The link opens that plan
                        and lets you change it, on any device; a second, view-only link lets travel companions
                        see the plan without changing it, and a QR code, a printable page and a calendar file are
                        offered alongside. The links are only as private as you keep them: anyone who has the
                        private link can open and change the plan, and a lost link cannot be recovered. You can
                        make a new link at any time, and the old links then stop working. Pages opened through a
                        link are marked so that search engines do not index them and browsers do not store
                        them, and the link is not passed on to other websites. Health and accessibility answers
                        are deleted when a plan is kept. Creating a link is optional and never required to plan
                        or view a trip.</p>
                </div>
            </div>

            <div class="panel">
                <div class="panel-head"><div><h2>2. DOT-accredited establishment partners</h2></div></div>
                <div class="panel-body legal-content">
                    <p>Businesses that are already DOT-accredited can claim their listing and manage it
                        through the partner portal. This <strong>does</strong> require an account, and we do
                        collect personal/business information: business name, contact person, email address,
                        phone number, and any accreditation certificate you upload for verification. This is
                        used solely to verify your accreditation claim, let you manage your own listing, and
                        respond to reviews. It is visible to DOT Region XI administrators for verification
                        purposes and is not sold or shared with third parties. It is kept while the account
                        is active.</p>
                </div>
            </div>

            <div class="panel">
                <div class="panel-head"><div><h2>3. DOT Region XI staff</h2></div></div>
                <div class="panel-body legal-content">
                    <p>Administrator accounts (name, email, login credentials) are used internally by DOT
                        Region XI staff to manage listings, review accreditation, and view tourism analytics.
                        This data is not visible to the public. Every sign-in, failed sign-in and change an
                        administrator makes is written to an audit log with the date, time, the record
                        affected and the IP address, so that changes can be traced. Passwords and the
                        contents typed into forms are never stored in the log.</p>
                </div>
            </div>

            <div class="panel">
                <div class="panel-head"><div><h2>4. Outside services and where data is stored</h2></div></div>
                <div class="panel-body legal-content">
                    <ul>
                        <li><strong>Map data (OpenStreetMap).</strong> The maps on the site are drawn in your
                            browser from small pieces of map data loaded from OpenStreetMap's public tile servers. Your
                            browser contacts those servers directly; ExploreDVO does not pass the request
                            through its own server. Each request tells OpenStreetMap your IP address, your
                            browser type, the website the request came from (the site's address, not the
                            specific page) and which part of the map you are looking at. If your itinerary
                            map is centred to include your starting point, that area is what is requested;
                            the starting point itself is not sent as coordinates.</li>
                        <li><strong>Routes and directions (OSRM).</strong> When you open the directions
                            for a day on an itinerary page, your browser asks the public routing server of
                            the OSRM project (router.project-osrm.org) for the route. The request contains
                            the map coordinates of that day's planned places, in order: the attractions, and
                            also the meals, shops and lodging that the itinerary lists for that day. For Day 1,
                            if you chose a starting point, the request also contains the coordinates of that
                            starting point, as the first place on the route. It does
                            not contain your name or anything else about you. As with any request, the
                            routing server also sees your IP address, your browser type and the website the
                            request came from. This is a free public server run by others; ExploreDVO does
                            not control it and cannot guarantee that it is available.</li>
                        <li><strong>Fonts (Google Fonts).</strong> The text styles used on the site
                            (Poppins, Alfa Slab One and Caveat) are loaded from Google's font servers on
                            every page. Your browser contacts those servers directly and they receive your
                            IP address, your browser type, the website the request came from and the font
                            files requested.</li>
                        <li><strong>Google Maps links (only if you click).</strong> Each day of an
                            itinerary has an "Open Day N in Google Maps" link. Nothing is sent to Google
                            until you click it. When you do, Google Maps opens in a new tab and receives, in
                            the link, the coordinates of that day's planned places (or the name and address
                            of a place that has no coordinates) in order. For Day 1, if you chose a starting
                            point, the link also carries the coordinates of that starting point as the first
                            place, and nothing else about you; it does not carry your name. Google handles that under its own terms.</li>
                        <li><strong>About these outside services.</strong> OpenStreetMap, OSRM, Google
                            Fonts and Google Maps are run by independent third parties, not by ExploreDVO or
                            DOT Region XI. They handle the information above under their own policies;
                            ExploreDVO does not control how long they keep it or where they process it, and
                            this policy does not describe that. ExploreDVO does not send them your name,
                            email or browser token.</li>
                        @if (app(\App\Services\Recommendation\AiSkeletonAdvisor::class)->enabled())
                        <li><strong>AI-assisted day plan (Groq).</strong> When you generate an itinerary, ExploreDVO's
                            server sends Groq, an outside AI service whose servers are outside the Philippines, a
                            description of the trip so that it can suggest which of the places the planner has already
                            chosen go together on each day and name each day. It receives the number of days, the
                            distance range, budget level and interests you chose, and, for each candidate place, its
                            name, type, price level and category tags. It does not receive your name, browser token,
                            starting point, dates, arrival time or anything you typed. The planner can only use places
                            it had already chosen and checks every suggestion; if Groq does not answer in time or
                            answers badly, the itinerary is made without it. Groq handles that information under its
                            own policies; ExploreDVO does not control how long it keeps it.</li>
                        @endif
                        <li><strong>Address search.</strong> If you type an address as your starting point,
                            the text you type is sent from our server to @if (filled(config('services.geoapify.key')))
                            Geoapify's address search service (outside the Philippines) @else
                            OpenStreetMap's address search service @endif to suggest matches.</li>
                        <li><strong>Your device's location.</strong> Only used if you press "Use my current
                            location" and allow it in your browser, and rounded to roughly 100&nbsp;metres
                            before it is stored.</li>
                        <li><strong>Hosting.</strong> ExploreDVO's data is stored on a cloud server provided
                            by DigitalOcean in Singapore.</li>
                    </ul>
                </div>
            </div>

            <div class="panel">
                <div class="panel-head"><div><h2>5. How this information is used</h2></div></div>
                <div class="panel-body legal-content">
                    <ul>
                        <li>Matching your stated preferences against destination attributes to recommend
                            places and build a day-by-day itinerary.</li>
                        <li>Finding patterns in anonymous, aggregate visitation data (which places tend to
                            be visited together) to suggest nearby meals, lodging, or shopping.</li>
                        <li>Producing verified visit counts per establishment from QR check-ins, and
                            aggregate satisfaction analytics from exit surveys, for DOT Region XI's own
                            tourism planning and reporting.</li>
                        <li>Verifying establishment accreditation claims.</li>
                        <li>Keeping the site secure and available.</li>
                    </ul>
                    <p>We do not sell any of this information, and we do not use it for advertising.</p>
                </div>
            </div>

            <div class="panel">
                <div class="panel-head"><div><h2>6. How we protect it</h2></div></div>
                <div class="panel-body legal-content">
                    <ul>
                        <li>Passwords are stored only as secure hashes, and sign-in, registration, trip and
                            private-link requests are rate-limited to slow down guessing and abuse.</li>
                        <li>Private link secrets are never stored, only their one-way hashes, so a copy of
                            the database cannot be used to open anyone's plan.</li>
                        <li>Administrator and partner pages need a sign-in and are limited by role; every
                            administrator change is logged.</li>
                        <li>The server accepts connections only for the website and for key-based
                            administration, the database is not reachable from the internet, repeated failed
                            sign-ins to the server are blocked, and security updates are applied
                            automatically.</li>
                        <li>The database and uploaded files are backed up nightly, and the newest backup is
                            also copied to a second computer.</li>
                    </ul>
                </div>
            </div>

            <div class="panel">
                <div class="panel-head"><div><h2>7. Your rights</h2></div></div>
                <div class="panel-body legal-content">
                    <p>Under the Data Privacy Act you have the right to be informed about how your personal
                        data is processed, to access it, to correct it, to object to its processing, to ask
                        for it to be blocked or erased, and to claim compensation for damage from its
                        unlawful use. For partner and staff accounts, write to us at the address below and
                        we will act on your request. For anonymous traveler records, which we cannot trace to
                        a person, the scheduled deletion described in section 1 applies, and so does the automatic deletion
                        of a kept plan {{ (int) config('privacy.kept_retention_days', 90) }}&nbsp;days after it was last opened. If you believe your
                        rights were not respected, you may also complain to the National Privacy Commission
                        (privacy.gov.ph).</p>
                </div>
            </div>

            <div class="panel" id="ra-10173">
                <div class="panel-head"><div><h2>8. Data Privacy Act (RA 10173) Notice</h2></div></div>
                <div class="panel-body legal-content">
                    <p>This platform is designed around data minimization, a core principle of Republic
                        Act No. 10173 (the Data Privacy Act of 2012): the traveler-facing side of the site
                        was deliberately built to need no account and no traveler-identifying information
                        at all; a traveler who wants to keep a plan uses a private link instead of an
                        account -- and any sensitive information a traveler does choose to share
                        (health or accessibility details) is collected only with consent, kept only for the
                        trip plan it was given with, deleted with it (or when the plan is kept with a private
                        link), and never linked to an identity.</p>
                    <p>Establishment partners and DOT staff accounts do involve personal and business data,
                        as described in sections 2 and 3 above, and that data is handled under the same Act's
                        requirements for lawful processing, proportionality, and security.</p>
                    <p>Questions, concerns, or requests regarding this notice can be sent to DOT Region XI at
                        <a href="mailto:{{ config('dot.contact_email') }}">{{ config('dot.contact_email') }}</a>.</p>
                </div>
            </div>

            <div class="panel">
                <div class="panel-head"><div><h2>9. Contact</h2></div></div>
                <div class="panel-body legal-content">
                    <p>{{ config('dot.office_address') }}<br>
                        <a href="mailto:{{ config('dot.contact_email') }}">{{ config('dot.contact_email') }}</a></p>
                </div>
            </div>

        </div>
    </div>
</div>
@endsection
