{{-- The microphone of the package's composer, included by composer.blade.php with its variables ($host, $ui): while it records, a bar with the wave, the timer, cancel and done stands in place of the composer actions, the field stays on view read-only until done, the speech is cut into phrases at pauses and each phrase is sent to the server as it ends. --}}
<span
    wire:ignore
    x-data="{
        state: 'idle',
        recorder: null,
        stream: null,
        chunks: [],
        timer: null,
        key: null,
        before: '',
        generation: 0,
        audio: null,
        analyser: null,
        frame: null,
        level: 0,
        levels: [],
        startedAt: 0,
        elapsed: 0,
        announcement: '',
        phrases: [],
        heard: false,
        phraseAt: 0,
        loudAt: 0,
        sending: false,
        stopping: false,
        paused: false,
        get open() {
            return this.state === 'recording' || this.state === 'transcribing';
        },
        get notice() {
            if (this.paused) {
                return this.captions.paused;
            }
            if (this.state !== 'transcribing') {
                return '';
            }
            const left = this.phrases.filter((phrase) => phrase.state === 'queued' || phrase.state === 'sending').length;
            if (left > 0) {
                return this.captions.queued.replace(':count', left);
            }
            const failed = this.phrases.filter((phrase) => phrase.state === 'failed').length;
            return failed > 0 ? this.captions.failed.replace(':count', failed) : '';
        },
        captions: {
            idle: @js(__('Dictate')),
            starting: @js(__('Dictate')),
            recording: @js(__('Recording')),
            transcribing: @js(__('Transcribing')),
            queued: @js(__('Transcribing :count more')),
            failed: @js(__('Not recognized :count. Retry or remove.')),
            phrase: @js(__('Not recognized: :reason')),
            paused: @js(__('Transcribing what you said, please wait')),
        },
        messages: {
            denied: @js(__('Microphone access is denied. Allow it in the browser settings.')),
            unsupported: @js(__('This browser cannot record sound.')),
            409: @js(__('This recording is still being transcribed. Try again in a moment.')),
            410: @js(__('The recording was already recognized. Record it again.')),
            422: @js(__('The recording was not accepted. Record it again, up to two minutes.')),
            429: @js(__('Too many recordings. Wait a minute and try again.')),
            502: @js(__('The speech service did not answer. Try again.')),
            failed: @js(__('Dictation failed. Check the connection and try again.')),
        },
        toggle() {
            if (this.state === 'idle') {
                this.record();
            }
        },
        async record() {
            if (! window.MediaRecorder || ! navigator.mediaDevices) {
                this.fail(this.messages.unsupported);
                return;
            }
            const type = ['audio/webm', 'audio/mp4'].find((kind) => MediaRecorder.isTypeSupported(kind));
            if (type === undefined) {
                this.fail(this.messages.unsupported);
                return;
            }
            // Set before the await: a second click while the browser asks for the microphone must not open a second recorder.
            this.state = 'starting';
            try {
                this.stream = await navigator.mediaDevices.getUserMedia({ audio: true });
            } catch (error) {
                this.fail(this.messages.denied);
                return;
            }
            this.chunks = [];
            this.recorder = new MediaRecorder(this.stream, { mimeType: type });
            this.recorder.ondataavailable = (event) => this.chunks.push(event.data);
            this.recorder.onstop = () => this.transcribe();
            this.recorder.start();
            this.phrases = [];
            this.sending = false;
            this.stopping = false;
            this.paused = false;
            this.begin();
            this.before = $refs.input.value;
            $refs.input.readOnly = true;
            this.state = 'recording';
            this.announcement = this.captions.recording;
            this.listen();
            this.timer = setTimeout(() => this.done(), 300000);
            $nextTick(() => $refs.dictationDone.focus());
        },
        done() {
            if (this.state !== 'recording') {
                return;
            }
            this.stopping = true;
            clearTimeout(this.timer);
            if (this.paused) {
                this.paused = false;
                this.quiet();
                this.stream.getTracks().forEach((track) => track.stop());
                this.state = 'transcribing';
                this.pump();
                return;
            }
            if (this.recorder.state !== 'inactive') {
                this.recorder.stop();
            }
        },
        resume() {
            if (! this.paused || this.state !== 'recording') {
                return;
            }
            this.paused = false;
            this.chunks = [];
            this.recorder.start();
            this.begin();
        },
        transcribe() {
            const blob = new Blob(this.chunks, { type: this.recorder.mimeType });
            this.chunks = [];
            if (this.heard) {
                this.phrases.push({
                    blob: blob,
                    key: crypto.randomUUID(),
                    length: performance.now() - this.phraseAt,
                    state: 'queued',
                    text: '',
                    error: '',
                });
            }
            if (this.stopping) {
                this.quiet();
                this.stream.getTracks().forEach((track) => track.stop());
                this.state = 'transcribing';
            } else if (! this.paused) {
                this.recorder.start();
                this.begin();
            }
            this.pump();
        },
        waiting() {
            return this.phrases
                .filter((phrase) => phrase.state === 'queued' || phrase.state === 'sending')
                .reduce((sum, phrase) => sum + phrase.length, 0);
        },
        cut() {
            if (this.state !== 'recording' || ! this.recorder || this.recorder.state !== 'recording') {
                return;
            }
            const now = performance.now();
            const length = now - this.phraseAt;
            if (this.level > 0.05) {
                this.heard = true;
                this.loudAt = now;
            }
            if (this.waiting() + length >= 45000) {
                this.paused = true;
                this.recorder.stop();
            } else if (length >= 15000 || (this.heard && length >= 3000 && now - this.loudAt > 800)) {
                this.recorder.stop();
            }
        },
        begin() {
            this.phraseAt = performance.now();
            this.loudAt = this.phraseAt;
            this.heard = false;
        },
        pump() {
            if (this.sending) {
                return;
            }
            const next = this.phrases.find((phrase) => phrase.state === 'queued');
            if (next) {
                next.state = 'sending';
                this.sending = true;
                this.send(next, 1, this.generation);
                return;
            }
            if (! this.stopping || this.state === 'idle') {
                return;
            }
            if (this.phrases.some((phrase) => phrase.state === 'failed')) {
                this.announcement = this.notice;
                return;
            }
            this.finish();
            $refs.input.dispatchEvent(new Event('input', { bubbles: true }));
            $refs.input.focus();
        },
        write() {
            const parts = [this.before.trim()];
            this.phrases.forEach((phrase) => {
                if (phrase.state === 'done' && phrase.text !== '') {
                    parts.push(phrase.text);
                }
            });
            $refs.input.value = parts.filter((part) => part !== '').join(' ');
            $refs.input.dispatchEvent(new Event('input', { bubbles: true }));
        },
        settled(phrase, state, text, error) {
            phrase.state = state;
            phrase.text = text;
            phrase.error = error;
            if (state === 'done') {
                phrase.blob = null;
                this.write();
                this.announcement = text;
            }
            this.sending = false;
            this.pump();
        },
        retry(phrase) {
            phrase.key = crypto.randomUUID();
            phrase.error = '';
            phrase.state = 'queued';
            this.pump();
        },
        remove(phrase) {
            this.phrases = this.phrases.filter((item) => item !== phrase);
            this.write();
            this.pump();
        },
        async send(phrase, attempt, generation) {
            const blob = phrase.blob;
            const body = new FormData();
            body.append('audio', blob, blob.type === 'audio/mp4' ? 'dictation.mp4' : 'dictation.webm');
            let response;
            try {
                response = await fetch($root.dataset.dictationUrl, {
                    method: 'POST',
                    body: body,
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'Idempotency-Key': phrase.key,
                        'X-CSRF-TOKEN': $refs.state.dataset.csrf,
                    },
                });
            } catch (error) {
                if (generation !== this.generation) {
                    return;
                }
                if (attempt < 3) {
                    setTimeout(() => this.send(phrase, attempt + 1, generation), 1000);
                    return;
                }
                this.settled(phrase, 'failed', '', this.messages.failed);
                return;
            }
            if (generation !== this.generation) {
                return;
            }
            const answer = await response.json().catch(() => ({}));
            if (generation !== this.generation) {
                return;
            }
            // Our own limiter (429 without a reason) and a key still in work (409): the same recording, the same key, after the wait.
            if ((response.status === 429 && ! answer.reason) || response.status === 409) {
                const wait = Number(response.headers.get('Retry-After')) || 1;
                setTimeout(() => {
                    if (generation === this.generation) {
                        this.send(phrase, attempt, generation);
                    }
                }, wait * 1000);
                return;
            }
            if (response.status !== 200) {
                this.settled(phrase, 'failed', '', (answer.reason && answer.message) || this.messages[response.status] || this.messages.failed);
                return;
            }
            this.settled(phrase, 'done', (answer.text || '').trim(), '');
        },
        cancel() {
            this.generation++;
            clearTimeout(this.timer);
            if (this.recorder) {
                this.recorder.onstop = null;
                if (this.recorder.state !== 'inactive') {
                    this.recorder.stop();
                }
            }
            this.quiet();
            this.stream.getTracks().forEach((track) => track.stop());
            this.phrases = [];
            this.paused = false;
            this.sending = false;
            $refs.input.value = this.before;
            $refs.input.dispatchEvent(new Event('input', { bubbles: true }));
            this.finish();
            $refs.input.focus();
        },
        finish() {
            $refs.input.readOnly = false;
            this.announcement = '';
            this.state = 'idle';
        },
        guard(event) {
            if (! this.open || event.key === 'Tab') {
                return;
            }
            if (event.target === $refs.input || event.target === $refs.input.form) {
                event.preventDefault();
                event.stopImmediatePropagation();
            }
        },
        leave(event) {
            if (this.phrases.some((phrase) => phrase.state === 'failed')) {
                event.preventDefault();
                event.returnValue = '';
            }
        },
        listen() {
            this.audio = new AudioContext();
            this.audio.resume();
            this.analyser = this.audio.createAnalyser();
            this.audio.createMediaStreamSource(this.stream).connect(this.analyser);
            this.levels = [];
            this.startedAt = performance.now();
            this.tick();
        },
        tick() {
            const samples = new Uint8Array(this.analyser.fftSize);
            this.analyser.getByteTimeDomainData(samples);
            this.level = Math.max(128 - Math.min(...samples), Math.max(...samples) - 128) / 128;
            this.elapsed = Math.floor((performance.now() - this.startedAt) / 1000);
            this.cut();
            this.draw();
            this.frame = requestAnimationFrame(() => this.tick());
        },
        draw() {
            const canvas = $refs.dictationWave;
            this.levels.push(this.level);
            this.levels = this.levels.slice(-24);
            const context = canvas.getContext('2d');
            context.clearRect(0, 0, canvas.width, canvas.height);
            context.fillStyle = getComputedStyle(canvas).color;
            this.levels.forEach((value, index) => {
                const height = Math.max(2, value * canvas.height);
                context.fillRect(index * 4, (canvas.height - height) / 2, 2, height);
            });
        },
        quiet() {
            cancelAnimationFrame(this.frame);
            if (this.audio) {
                this.audio.close();
            }
            this.audio = null;
            this.analyser = null;
        },
        clock() {
            return Math.floor(this.elapsed / 60) + ':' + String(this.elapsed % 60).padStart(2, '0');
        },
        fail(message) {
            this.notify({ level: 'danger', title: message });
            this.finish();
        },
    }"
    data-dictation-url="{{ $host->endpoint('dictation') }}"
    data-agents-ignore
    x-bind:data-dictation-state="state"
    x-on:keydown.window.capture="guard($event)"
    x-on:beforeinput.window.capture="guard($event)"
    x-on:submit.window.capture="guard($event)"
    x-on:beforeunload.window="leave($event)"
>
    <x-dynamic-component :component="$ui.'::icon-button'"
        icon="heroicon-m-microphone"
        color="gray"
        size="sm"
        :label="__('Dictate')"
        aria-pressed="false"
        x-on:click="toggle()"
        x-bind:aria-pressed="state === 'recording' ? 'true' : 'false'"
        x-bind:aria-label="captions[state]"
        x-bind:title="captions[state]"
        x-bind:disabled="state === 'starting' || state === 'transcribing'"
        x-show="! open"
    />
    <span class="fi-agent-composer-actions" data-dictation-bar="" x-show="open" x-cloak>
        <span class="fi-chat-status" data-dictation-notice role="status" x-show="notice !== ''" x-text="notice"></span>
        <template x-for="phrase in phrases.filter((phrase) => phrase.state === 'failed')">
            <span class="fi-agent-composer-actions" data-dictation-failed>
                <span class="fi-chat-status"><span class="fi-chat-foot-note-bad" x-text="captions.phrase.replace(':reason', phrase.error)"></span></span>
                <x-dynamic-component :component="$ui.'::button'" size="xs" color="gray" data-dictation-retry x-on:click="retry(phrase)">{{ __('Retry') }}</x-dynamic-component>
                <x-dynamic-component :component="$ui.'::button'" size="xs" color="gray" data-dictation-remove x-on:click="remove(phrase)">{{ __('Remove') }}</x-dynamic-component>
            </span>
        </template>
        <x-dynamic-component :component="$ui.'::button'" size="xs" color="gray" data-dictation-resume x-show="paused" x-on:click="resume()">{{ __('Continue recording') }}</x-dynamic-component>
        {{-- The wave paints in the badge's text colour (draw() reads getComputedStyle(canvas).color). --}}
        <span class="fi-chat-status"><canvas x-ref="dictationWave" data-dictation-wave width="96" height="24" aria-hidden="true"></canvas></span>
        <span class="fi-chat-status"><span data-dictation-timer role="timer" x-text="clock()"></span></span>
        <x-dynamic-component :component="$ui.'::icon-button'"
            icon="heroicon-m-x-mark"
            color="gray"
            size="sm"
            :label="__('Cancel recording. Speech already recognized is still counted.')"
            data-dictation-cancel
            x-on:click="cancel()"
        />
        <x-dynamic-component :component="$ui.'::icon-button'"
            icon="heroicon-m-check"
            color="gray"
            size="sm"
            :label="__('Stop recording')"
            x-ref="dictationDone"
            data-dictation-done
            x-on:click="done()"
            x-bind:disabled="state !== 'recording'"
        />
    </span>
    <span class="fi-chat-ui-sr" data-dictation-live aria-live="polite" x-text="announcement"></span>
</span>
