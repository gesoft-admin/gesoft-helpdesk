{{--
    The remote-support panel, rendered into the conversation sidebar by the
    `conversation.after_customer_sidebar` hook.

    Every value comes from the $conversation the hook hands us, from the
    authenticated agent, or from this module's own row for the conversation —
    which is what helpdesk-rust told this server. No credential reaches this
    template: the backend's address and its ops token stay in config, and the
    panel's own routes are the browser's only way to reach either.
--}}
<div class="conv-sidebar-block gesoft-rs-block"
     id="gesoft-rs-panel"
     data-conversation-id="{{ $conversation->id }}"
     data-url-start="{{ route('gesoftremotesupport.start', ['conversation_id' => $conversation->id]) }}"
     data-url-close="{{ route('gesoftremotesupport.close', ['conversation_id' => $conversation->id]) }}"
     data-url-status="{{ route('gesoftremotesupport.status', ['conversation_id' => $conversation->id]) }}"
     data-url-technician="{{ route('gesoftremotesupport.technician', ['conversation_id' => $conversation->id]) }}"
     data-url-access="{{ route('gesoftremotesupport.access', ['conversation_id' => $conversation->id]) }}"
     @if (config('gesoftremotesupport.official_delivery') && $conversation->isChat())
     data-url-admit="{{ route('gesoftremotesupport.admit_chat_ip', ['conversation_id' => $conversation->id]) }}"
     @endif>

    <div class="sidebar-block-header2">
        <strong>{{ __('Gesoft Remote Support') }}</strong>
    </div>

    <div class="gesoft-rs-body">
        {{--
            Whether the agent's own machine can reach our RustDesk server. The
            firewall opens per address, so an agent whose address was never
            admitted cannot connect to anyone, and nothing else on screen would
            say so. Filled in by module.js; Start renews it.
        --}}
        <div class="gesoft-rs-access" style="display:none">
            <div class="gesoft-rs-access-msg"></div>
            <div class="gesoft-rs-access-other text-help" style="display:none">{{ __('RustDesk on another computer or network? Use "My RustDesk client" below, from that computer.') }}</div>
            <button type="button" class="btn btn-default btn-xs gesoft-rs-access-grant" style="display:none"
                    data-label-open="{{ __('Open access from this computer') }}"
                    data-label-extend="{{ __('Extend access') }}"></button>
        </div>


        {{--
            Deliberately not "Connected" or "Online". The backend reports that
            a client has told it an ID, which is not the same as that client
            being registered, reachable, or in a session with anyone.
        --}}
        @php($rsState = $session->toState())
        <div class="gesoft-rs-hint text-help" @if (!$rsState['is_active'] || $rsState['is_official']) style="display:none" @endif>
            {{ __('Send the customer link. The RustDesk ID appears here once their client reports it.') }}
        </div>
        {{--
            The official RustDesk app reports nothing to us: the customer
            unlocks their address from the link's page (or the agent unlocks
            the chat visitor's), and reads out the ID RustDesk shows.
        --}}
        <div class="gesoft-rs-hint-official text-help" @if (!$rsState['is_official']) style="display:none" @endif>
            {{ __('Send the customer link. They download RustDesk there, or press "I already have RustDesk installed", and read you the ID RustDesk shows.') }}
        </div>

        <div class="gesoft-rs-actions">
            {{--
                While a session is open the same button resends its link: the
                same code again, posted again in a chat. A session that has
                ended gets a new one; Close ends a link on purpose.
            --}}
            {{--
                Only when the Store is offered: the operator decides how this
                customer gets the client. The customer's link is the same either
                way and its page shows only the way chosen here.
            --}}
            @if (config('gesoftremotesupport.store_delivery') || config('gesoftremotesupport.official_delivery'))
                <select class="form-control input-sm gesoft-rs-delivery" title="{{ __('How the customer gets the support app') }}"
                        style="display:inline-block; width:auto; margin-bottom:4px">
                    <option value="portable">{{ __('Download (exe)') }}</option>
                    @if (config('gesoftremotesupport.store_delivery'))
                        <option value="store">{{ __('Microsoft Store app') }}</option>
                    @endif
                    @if (config('gesoftremotesupport.official_delivery'))
                        <option value="official">{{ __('RustDesk (official app)') }}</option>
                    @endif
                </select>
            @endif
            <button type="button" class="btn btn-primary btn-sm gesoft-rs-start" @if ($session->isBusy()) disabled data-busy="1" @endif
                    data-label-start="{{ __('Start Remote Support') }}"
                    data-label-renew="{{ __('Resend link') }}">
                {{ $session->isActive() ? __('Resend link') : __('Start Remote Support') }}
            </button>
            {{--
                Enabled once the customer's client has reported an ID
                (viewer-launch.js), so it comes after Start, as the next step.
            --}}
            @if (config('gesoftremotesupport.viewer_enabled'))
                <button type="button" class="btn btn-default btn-sm gesoft-rs-web" disabled
                        title="{{ __('Connect to the customer\'s computer from this browser, without installing RustDesk.') }}"
                        data-url="{{ route('gesoftremotesupport.viewer', ['conversation_id' => $conversation->id], false) }}">
                    {{ __('Remote control in browser') }}
                </button>
            @endif
            <button type="button" class="btn btn-default btn-sm gesoft-rs-close" @if (!$session->isActive()) disabled @endif>
                {{ __('Close Session') }}
            </button>
        </div>

        <div class="gesoft-rs-msg text-help"></div>

        {{--
            Official app, chat conversations: unlock the address the visitor's
            own browser is chatting from, for a customer who will not open the
            link. Its own message line, so the session poll does not clear it.
        --}}
        @if (config('gesoftremotesupport.official_delivery') && $conversation->isChat())
            <div class="gesoft-rs-admit-box" @if (!$rsState['is_official']) style="display:none" @endif>
                <button type="button" class="btn btn-default btn-sm gesoft-rs-admit"
                        title="{{ __('Admit the address the customer is chatting from to our RustDesk server, for as long as this session runs.') }}">
                    {{ __('Unlock the chat visitor\'s address') }}
                </button>
                <div class="gesoft-rs-admit-msg text-help" role="status" aria-live="polite"></div>
            </div>
        @endif

        {{-- Details below the actions, so the buttons stay in the same place. --}}
        <ul class="sidebar-block-list gesoft-rs-list">
            <li>
                <span class="gesoft-rs-key">{{ __('Status') }}</span>
                <span class="label {{ $session->statusClass() }} gesoft-rs-status">{{ $session->statusLabel() }}</span>
            </li>
            <li>
                <span class="gesoft-rs-key">{{ __('Session') }}</span>
                <span class="gesoft-rs-val gesoft-rs-session-ref">{{ $session->helpdesk_session_id ? '#'.$session->helpdesk_session_id : '—' }}</span>
            </li>
            <li>
                <span class="gesoft-rs-key">{{ __('Code') }}</span>
                <span class="gesoft-rs-val gesoft-rs-code">{{ $session->code ?: '—' }}</span>
            </li>
            <li class="gesoft-rs-link-row" @if (!$session->customerUrl()) style="display:none" @endif>
                <span class="gesoft-rs-key">{{ __('Customer link') }}</span>
                <span class="gesoft-rs-val">
                    <a href="{{ $session->customerUrl() ?: '#' }}" class="gesoft-rs-link" target="_blank" rel="noopener noreferrer">{{ $session->customerUrl() ?: '' }}</a>
                    <button type="button" class="btn btn-link btn-xs gesoft-rs-copy" title="{{ __('Copy') }}">{{ __('Copy') }}</button>
                </span>
            </li>
            <li class="gesoft-rs-ip-row" @if (!$rsState['customer_ip']) style="display:none" @endif>
                <span class="gesoft-rs-key">{{ __('Unlocked address') }}</span>
                <span class="gesoft-rs-val gesoft-rs-ip">{{ $rsState['customer_ip'] }}</span>
            </li>
            <li>
                <span class="gesoft-rs-key">{{ __('RustDesk ID') }}</span>
                <span class="gesoft-rs-val gesoft-rs-remote-id">{{ $session->remote_id ?: '—' }}</span>
            </li>
            {{--
                An ID on its own never meant the client reached us: one that
                found another rendezvous server reports an ID too. This row is
                the backend's answer to that, checked against hbbs, and it is
                shown next to the ID rather than folded into the status so the
                two claims stay separable.
            --}}
            <li class="gesoft-rs-registration-row" @if (!$session->registrationLabel()) style="display:none" @endif>
                <span class="gesoft-rs-key">{{ __('Registration') }}</span>
                <span class="label {{ $session->registrationClass() }} gesoft-rs-registration">{{ $session->registrationLabel() }}</span>
            </li>
            {{--
                Only for the Microsoft Store build: which client, and whether an
                earlier session reported the same installation. Self-reported,
                so worded as "probably".
            --}}
            <li class="gesoft-rs-client-row" @if (!$session->clientLabel()) style="display:none" @endif>
                <span class="gesoft-rs-key">{{ __('Client') }}</span>
                <span class="gesoft-rs-val gesoft-rs-client">{{ $session->clientLabel() }}</span>
                <span class="gesoft-rs-val gesoft-rs-same-instance help-block">{{ $session->sameInstanceLabel() }}</span>
            </li>
            <li class="gesoft-rs-expires-row" @if (!$session->expires_at) style="display:none" @endif>
                <span class="gesoft-rs-key">{{ __('Expires') }}</span>
                <span class="gesoft-rs-val gesoft-rs-expires">{{ $session->expires_at ? $session->expires_at->toDateTimeString() : '' }}</span>
            </li>
            <li>
                <span class="gesoft-rs-key">{{ __('Conversation') }}</span>
                <span class="gesoft-rs-val">#{{ $conversation->number }} <span class="text-help">(id {{ $conversation->id }})</span></span>
            </li>
            <li>
                <span class="gesoft-rs-key">{{ __('Mailbox') }}</span>
                <span class="gesoft-rs-val">{{ $conversation->mailbox->name ?? '—' }}</span>
            </li>
            <li>
                <span class="gesoft-rs-key">{{ __('Agent') }}</span>
                <span class="gesoft-rs-val">{{ $user->getFullName() }} <span class="text-help">(id {{ $user->id }})</span></span>
            </li>
        </ul>

        {{--
            The agent's own RustDesk client. It has to be pointed at our server,
            and our firewall has to let the agent's machine in; a link used from
            that machine does both. The links are filled in by module.js from
            the technician route, and expire in minutes.
        --}}
        <div class="gesoft-rs-tech">
            <button type="button" class="btn btn-link btn-xs gesoft-rs-tech-get">{{ __('My RustDesk client') }}</button>
            <div class="gesoft-rs-tech-links" style="display:none">
                <div><span class="gesoft-rs-key">Windows</span> <a href="#" class="gesoft-rs-tech-windows">{{ __('Download (.exe)') }}</a></div>
                <div class="gesoft-rs-tech-linux-row">
                    <span class="gesoft-rs-key">Linux</span> <button type="button" class="btn btn-link btn-xs gesoft-rs-tech-copy">{{ __('Copy command') }}</button>
                    <code class="gesoft-rs-tech-linux"></code>
                </div>
                <div><span class="gesoft-rs-key">{{ __('Access only') }}</span> <a href="#" class="gesoft-rs-tech-open" target="_blank" rel="noopener noreferrer">{{ __('Open from this machine') }}</a></div>
                <div class="text-help gesoft-rs-tech-note"></div>
            </div>
        </div>
    </div>
</div>
