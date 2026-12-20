// Gemeinsame Bedienleiste für Übe-Audios und MIDI-Dateien.
//
// Bis Dezember 2026 spielten Übe-Audios über das eingebaute <audio controls>
// und MIDI-Dateien über html-midi-player - zwei Abspieler, die verschieden
// aussahen und sich verschieden bedienten. Jetzt teilen beide diese Leiste:
// Abspielen/Anhalten, Zeit, Position, Ton aus, Lautstärke und Tempo. Das Tempo
// ersetzt die Wiedergabegeschwindigkeit aus dem Menü des Browser-Abspielers
// (dieselben Stufen), Lautstärke und Ton aus dessen Regler.
//
// <audio-player> steht hier, <midi-player> in midi-player.js; beide bauen auf
// BasePlayer auf. Die Leiste steht im normalen DOM (kein Shadow-DOM), damit die
// Gestaltung aus style.css kommt und kein <style>-Block zur Laufzeit nötig ist.
(function (root) {
    const PLAYBACK_RATES = [0.25, 0.5, 0.75, 1, 1.25, 1.5, 1.75, 2];

    function formatTime(value) {
        const total = Number.isFinite(value) && value > 0 ? Math.floor(value) : 0;
        const seconds = total % 60;
        const minutes = Math.floor(total / 60) % 60;
        const hours = Math.floor(total / 3600);
        const ss = String(seconds).padStart(2, '0');

        if (hours > 0) {
            return hours + ':' + String(minutes).padStart(2, '0') + ':' + ss;
        }

        return minutes + ':' + ss;
    }

    function clampPosition(value, duration) {
        if (!Number.isFinite(value) || value < 0) {
            return 0;
        }

        return Math.min(value, duration);
    }

    // Wie beim bisherigen MIDI-Player hält ein Start den bisherigen Abspieler
    // an - jetzt über Audio und MIDI hinweg, und auch einen, der noch lädt:
    // der spielte sonst nach dem Laden los.
    function createPlaybackRegistry() {
        let current = null;

        return {
            claim(player) {
                if (current && current !== player) {
                    current.stop();
                }
                current = player;
            },
            isCurrent(player) {
                return current === player;
            },
        };
    }

    const api = { PLAYBACK_RATES, formatTime, clampPosition, createPlaybackRegistry };

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = api;
    }

    if (!root.customElements || typeof root.HTMLElement === 'undefined') {
        return;
    }

    const registry = createPlaybackRegistry();

    function icon(name) {
        const element = root.document.createElement('i');
        element.className = 'bi bi-' + name;
        element.setAttribute('aria-hidden', 'true');

        return element;
    }

    function rateLabel(rate) {
        return String(rate).replace('.', ',') + '×';
    }

    function messageOf(error) {
        return String(error && error.message ? error.message : error);
    }

    /**
     * Grundgerüst beider Abspieler. Eine Unterklasse liefert:
     * _load() (Promise oder synchron), _play(offset, rate), _halt(),
     * _currentPosition(), _seekTo(position), _applyRate(rate),
     * _applyVolume(volume, muted), _duration(), optional _unlock() und
     * _startOffset(position). Am Ende ruft sie _finished(), bei einem Fehler
     * _fail(message).
     *
     * Zustände: idle (nicht geladen), loading, ready, playing, error.
     */
    class BasePlayer extends root.HTMLElement {
        constructor() {
            super();
            this._state = 'idle';
            this._loaded = false;
            this._loadToken = 0;
            this._position = 0;
            this._rate = 1;
            this._volume = 1;
            this._lastVolume = 1;
            this._muted = false;
            this._seeking = false;
            this._frame = null;
        }

        connectedCallback() {
            if (this._panel) {
                return;
            }

            if (!this.hasAttribute('role')) {
                this.setAttribute('role', 'group');
            }
            this._render();
            this._setState('idle');
        }

        disconnectedCallback() {
            this.stop();
        }

        get src() {
            return this.getAttribute('src');
        }

        get playing() {
            return this._state === 'playing';
        }

        get currentTime() {
            return this.playing ? this._currentPosition() : this._position;
        }

        get duration() {
            return this._loaded ? this._duration() : 0;
        }

        start() {
            if (this._state === 'error' || this._state === 'loading' || this.playing) {
                return;
            }

            registry.claim(this);
            // Muss im Klick selbst passieren: Safari gibt Ton nur innerhalb der
            // Bedienhandlung frei, nicht nach einem await.
            this._unlock();

            if (this._loaded) {
                this._begin();
                return;
            }

            this._setState('loading');
            const token = ++this._loadToken;
            let pending;
            try {
                pending = this._load();
            } catch (error) {
                this._fail(messageOf(error));
                return;
            }

            if (pending && typeof pending.then === 'function') {
                pending.then(() => {
                    // Inzwischen angehalten, verdrängt oder von der Seite genommen:
                    // dann nicht mehr losspielen.
                    if (token !== this._loadToken || !this.isConnected) {
                        return;
                    }
                    this._loaded = true;
                    this._setState('ready');
                    this._updateTotal();
                    this.dispatchEvent(new CustomEvent('load'));
                    this._begin();
                }, (error) => {
                    if (token !== this._loadToken) {
                        return;
                    }
                    this._fail(messageOf(error));
                });

                return;
            }

            this._loaded = true;
            this._setState('ready');
            this._begin();
        }

        stop() {
            if (this._state === 'loading') {
                this._loadToken++;
                this._setState('idle');
                return;
            }

            if (!this.playing) {
                return;
            }

            this._position = this._currentPosition();
            this._halt();
            this._end(false);
        }

        _begin() {
            const offset = this._startOffset(this._position);
            this._position = offset;
            this._applyVolume(this._volume, this._muted);
            this._setState('playing');
            this.dispatchEvent(new CustomEvent('start'));
            this._tick();

            let started;
            try {
                started = this._play(offset, this._rate);
            } catch (error) {
                this._halt();
                this._fail(messageOf(error));
                return;
            }

            if (started && typeof started.catch === 'function') {
                started.catch((error) => {
                    if (!this.playing) {
                        return;
                    }
                    this._halt();
                    // Blockiert der Browser das Abspielen, bleibt der Abspieler
                    // bedienbar und lässt sich von Hand starten.
                    if (error && error.name === 'NotAllowedError') {
                        this._end(false);
                        return;
                    }
                    this._fail(messageOf(error));
                });
            }
        }

        _finished() {
            if (!this.playing) {
                return;
            }
            this._halt();
            this._position = this._duration();
            this._end(true);
        }

        _end(finished) {
            this._setState('ready');
            this._showPosition(this._position);
            this.dispatchEvent(new CustomEvent('stop', { detail: { finished } }));
        }

        _fail(message) {
            if (this._state === 'error') {
                return;
            }
            this._setState('error');
            this._panel.title = message;
            this.dispatchEvent(new CustomEvent('error', { detail: { message } }));
        }

        _unlock() {
        }

        _startOffset(position) {
            const duration = this._duration();

            return position >= duration ? 0 : position;
        }

        _tick() {
            if (this._frame !== null || typeof root.requestAnimationFrame !== 'function') {
                return;
            }

            const step = () => {
                if (!this.playing) {
                    this._frame = null;
                    return;
                }
                const position = this._currentPosition();
                // Rückfall, falls das Ende-Ereignis verloren ging (etwa im
                // Hintergrund-Tab): wer am Ende steht, ist fertig.
                if (this.duration > 0 && position >= this.duration) {
                    this._frame = null;
                    this._finished();
                    return;
                }
                if (!this._seeking) {
                    this._showPosition(position);
                }
                this._frame = root.requestAnimationFrame(step);
            };
            this._frame = root.requestAnimationFrame(step);
        }

        _render() {
            const doc = root.document;

            const panel = doc.createElement('div');
            panel.className = 'media-player';

            const play = doc.createElement('button');
            play.type = 'button';
            play.className = 'media-player__play';
            play.append(icon('play-fill'));
            play.addEventListener('click', () => {
                if (this.playing) {
                    this.stop();
                } else {
                    this.start();
                }
            });

            // Die Zeit lesen Screenreader über aria-valuetext der Position.
            const time = doc.createElement('span');
            time.className = 'media-player__time';
            time.setAttribute('aria-hidden', 'true');
            const current = doc.createElement('span');
            current.textContent = '0:00';
            const total = doc.createElement('span');
            total.textContent = '0:00';
            time.append(current, ' / ', total);

            const seek = doc.createElement('input');
            seek.type = 'range';
            seek.className = 'media-player__seek form-range';
            seek.min = '0';
            seek.max = '0';
            seek.step = 'any';
            seek.value = '0';
            seek.setAttribute('aria-label', 'Position');
            seek.addEventListener('input', () => {
                this._seeking = true;
                this._showPosition(Number(seek.value));
            });
            seek.addEventListener('change', () => {
                const position = clampPosition(Number(seek.value), this.duration);
                this._seeking = false;
                this._position = position;
                if (this.playing) {
                    this._seekTo(position);
                }
                this._showPosition(position);
            });

            const mute = doc.createElement('button');
            mute.type = 'button';
            mute.className = 'media-player__mute';
            mute.addEventListener('click', () => {
                if (this._silent()) {
                    this._muted = false;
                    if (this._volume === 0) {
                        this._volume = this._lastVolume;
                    }
                } else {
                    this._muted = true;
                }
                this._applyVolume(this._volume, this._muted);
                this._showVolume();
            });

            const volume = doc.createElement('input');
            volume.type = 'range';
            volume.className = 'media-player__volume form-range';
            volume.min = '0';
            volume.max = '1';
            volume.step = '0.05';
            volume.value = '1';
            volume.setAttribute('aria-label', 'Lautstärke');
            volume.addEventListener('input', () => {
                this._volume = Number(volume.value);
                if (this._volume > 0) {
                    this._lastVolume = this._volume;
                }
                this._muted = this._volume === 0;
                this._applyVolume(this._volume, this._muted);
                this._showVolume();
            });

            const speed = doc.createElement('select');
            speed.className = 'media-player__rate form-select form-select-sm';
            speed.setAttribute('aria-label', 'Tempo');
            PLAYBACK_RATES.forEach((rate) => {
                const option = doc.createElement('option');
                option.value = String(rate);
                option.textContent = rateLabel(rate);
                option.selected = rate === 1;
                speed.append(option);
            });
            speed.addEventListener('change', () => {
                this._rate = Number(speed.value);
                if (this.playing) {
                    this._applyRate(this._rate);
                }
            });

            panel.append(play, time, seek, mute, volume, speed);
            this.append(panel);

            this._panel = panel;
            this._playButton = play;
            this._currentLabel = current;
            this._totalLabel = total;
            this._seekBar = seek;
            this._muteButton = mute;
            this._volumeBar = volume;
            this._rateSelect = speed;
            this._showVolume();
        }

        _silent() {
            return this._muted || this._volume === 0;
        }

        _setState(state) {
            this._state = state;
            if (!this._panel) {
                return;
            }

            const panel = this._panel;
            panel.classList.toggle('is-loading', state === 'loading');
            panel.classList.toggle('is-playing', state === 'playing');
            panel.classList.toggle('is-error', state === 'error');
            panel.setAttribute('aria-busy', state === 'loading' ? 'true' : 'false');

            // aria-disabled statt disabled: Ein gesperrter Knopf verliert den
            // Tastaturfokus, und der stünde nach dem Laden auf der Seite.
            const blocked = state === 'loading' || state === 'error';
            this._playButton.setAttribute('aria-disabled', blocked ? 'true' : 'false');
            this._seekBar.disabled = blocked || !this._loaded;

            const name = state === 'error' ? 'exclamation-circle-fill' : (state === 'playing' ? 'pause-fill' : 'play-fill');
            this._playButton.replaceChildren(icon(name));
            this._playButton.setAttribute('aria-label', state === 'playing' ? 'Anhalten' : 'Abspielen');
            if (state !== 'error') {
                panel.removeAttribute('title');
            }
        }

        _updateTotal() {
            const duration = this.duration;
            this._seekBar.max = String(duration);
            this._totalLabel.textContent = formatTime(duration);
            this._seekBar.disabled = this._state === 'loading' || this._state === 'error' || !this._loaded;
            this._showPosition(this.currentTime);
        }

        _showPosition(position) {
            const value = clampPosition(position, this.duration);
            this._seekBar.value = String(value);
            this._currentLabel.textContent = formatTime(value);
            this._seekBar.setAttribute('aria-valuetext', formatTime(value) + ' von ' + formatTime(this.duration));
        }

        _showVolume() {
            const silent = this._silent();
            this._muteButton.replaceChildren(icon(silent ? 'volume-mute-fill' : 'volume-up-fill'));
            this._muteButton.setAttribute('aria-label', silent ? 'Ton an' : 'Ton aus');
            this._muteButton.setAttribute('aria-pressed', silent ? 'true' : 'false');
            this._volumeBar.value = String(silent ? 0 : this._volume);
        }
    }

    /**
     * Übe-Audio (MP3 und Co.) über ein verborgenes <audio>-Element im Abspieler.
     *
     * Geladen wird erst beim ersten Abspielen, wie zuvor mit preload="none".
     * play() läuft dabei synchron im Klick, sonst verweigert Safari den Ton.
     * Das Element hängt im Dokument, damit Sperrbildschirm und
     * Medienbenachrichtigung es steuern können; hält es dort jemand an oder
     * startet es, zieht die Leiste nach.
     */
    class AudioPlayer extends BasePlayer {
        _load() {
            const audio = root.document.createElement('audio');
            audio.preload = 'auto';
            audio.hidden = true;
            audio.src = this.src;
            audio.addEventListener('loadedmetadata', () => {
                this._updateTotal();
                this.dispatchEvent(new CustomEvent('load'));
            });
            audio.addEventListener('durationchange', () => this._updateTotal());
            audio.addEventListener('ended', () => this._finished());
            audio.addEventListener('pause', () => {
                // Eigenes Anhalten hat den Zustand schon umgestellt; das Ende
                // meldet 'ended'.
                if (!this.playing || audio.ended) {
                    return;
                }
                this._position = audio.currentTime;
                this._end(false);
            });
            audio.addEventListener('play', () => {
                if (this.playing || this._state === 'error') {
                    return;
                }
                registry.claim(this);
                this._setState('playing');
                this.dispatchEvent(new CustomEvent('start'));
                this._tick();
            });
            audio.addEventListener('error', () => {
                if (this.playing) {
                    this._halt();
                }
                this._fail('Die Datei lässt sich nicht abspielen.');
            });
            this._audio = audio;
            this.append(audio);
        }

        _duration() {
            const duration = this._audio ? this._audio.duration : 0;

            return Number.isFinite(duration) ? duration : 0;
        }

        _startOffset(position) {
            const duration = this._duration();

            return duration > 0 && position >= duration ? 0 : position;
        }

        _play(offset, rate) {
            const audio = this._audio;
            if (Math.abs(audio.currentTime - offset) > 0.01) {
                audio.currentTime = offset;
            }
            audio.playbackRate = rate;

            return audio.play();
        }

        _halt() {
            this._audio.pause();
        }

        _currentPosition() {
            return this._audio.currentTime;
        }

        _seekTo(position) {
            this._audio.currentTime = position;
        }

        _applyRate(rate) {
            this._audio.playbackRate = rate;
        }

        _applyVolume(volume, muted) {
            if (!this._audio) {
                return;
            }
            this._audio.volume = volume;
            this._audio.muted = muted;
        }
    }

    root.ChorMediaPlayer = Object.assign({ BasePlayer }, api);

    if (!root.customElements.get('audio-player')) {
        root.customElements.define('audio-player', AudioPlayer);
    }
})(typeof window !== 'undefined' ? window : globalThis);
