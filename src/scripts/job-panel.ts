type Command = 'start' | 'cancel' | 'clear';
type Operation = 'status' | Command;
type State = 'empty' | 'unavailable' | 'queued' | 'running' | 'retry_wait' | 'cancelling' | 'cancelled' | 'completed' | 'failed';
type TimeKey = 'started' | 'progress' | 'heartbeat' | 'finished' | 'retry' | 'refreshed';

interface DisplayTime {
    iso: string;
    label: string;
}

interface Activity {
    sequence: number;
    severity: 'info' | 'warning' | 'error';
    level: string;
    code: string;
    time: DisplayTime;
    message: string;
}

/** Versioned public snapshot shared by the server-rendered view and authenticated Ajax responses. */
interface PanelReport {
    schema: 1;
    run_id: string | null;
    revision: number;
    state: State;
    label: string;
    icon: string;
    terminal: boolean;
    phase: string | null;
    processed: number;
    total: number | null;
    accuracy: 'exact' | 'estimated' | null;
    progress: {text: string; percent: number | null; percent_label: string} | null;
    times: Record<TimeKey, DisplayTime | null>;
    metrics: {label: string; value: string}[];
    actions: Command[];
    retry_attempts: number;
    error: {code: string; message: string; phase: string; attempt: number} | null;
    messages: string[];
    results_url: string;
    events: Activity[];
    next: number;
    more: boolean;
    truncated: boolean;
}

interface PanelConfig {
    key: string;
    pinned: string | null;
    endpoint: string;
    requests: Record<Operation, {action: string; nonce: string}>;
    strings: {disconnected: string; unavailable: string};
    report: PanelReport;
}

type AjaxResponse = {success: true; data: PanelReport} | {success: false; data: {code: string; message: string}};

const pollInterval = 5000;
const maxBackoff = 60000;
const requestTimeout = 15000;
const activityLimit = 100;
const selector = '[data-job-panel]';

class RequestError extends Error {
    constructor(readonly code: string, message: string) {
        super(message);
    }
}

/** Manage one panel's report, request lifecycle, and updates to its own DOM subtree. */
class JobPanelController {
    private report: PanelReport;
    private readonly buttons: NodeListOf<HTMLButtonElement>;
    private readonly refreshButton: HTMLButtonElement;
    private readonly rows = new Map<number, HTMLLIElement>();
    private readonly listeners = new AbortController();
    private request: AbortController | null = null;
    private timer = 0;
    private failures = 0;
    private commandPending = false;
    private blocked = false;

    constructor(private readonly root: HTMLElement, private readonly config: PanelConfig) {
        this.report = config.report;
        this.buttons = root.querySelectorAll<HTMLButtonElement>('[data-job-action]');
        this.refreshButton = this.element<HTMLButtonElement>('refresh');
    }

    /** Connect controls and start polling if the initial report needs updates. */
    mount(): void {
        const {signal} = this.listeners;
        this.root.addEventListener('click', (event) => {
            const target = event.target;

            if (!(target instanceof HTMLButtonElement) || target.closest(selector) !== this.root) {
                return;
            }

            if (target === this.refreshButton) {
                void this.refresh();
            } else {
                const command = target.dataset.jobAction as Command;

                if (!target.disabled && this.report.actions.includes(command)) {
                    void this.sendCommand(command);
                }
            }
        }, {signal});

        document.addEventListener('visibilitychange', () => {
            window.clearTimeout(this.timer);

            if (!document.hidden && this.shouldPoll()) {
                void this.refresh();
            }
        }, {signal});

        window.addEventListener('online', () => {
            if (this.shouldPoll()) {
                void this.refresh();
            }
        }, {signal});

        this.refreshButton.hidden = false;
        this.applyReport(this.report);
        this.schedule();
    }

    /** Refresh the snapshot and continue from the last committed activity sequence. */
    async refresh(): Promise<void> {
        if (!this.request) {
            await this.send('status');
        }
    }

    /** Send one user command, superseding an in-flight status read. */
    private async sendCommand(command: Command): Promise<void> {
        if (this.commandPending || this.blocked) {
            return;
        }

        this.request?.abort();
        this.commandPending = true;
        this.updateControls();

        await this.send(command);
    }

    /** Stop the controller when its panel leaves the page. */
    dispose(): void {
        this.listeners.abort();
        this.request?.abort();
        window.clearTimeout(this.timer);
    }

    /** Apply a newer snapshot and keep interactive elements in place. */
    private applyReport(report: PanelReport): void {
        if (report.run_id === this.report.run_id && report.revision < this.report.revision) {
            return;
        }

        if (report.run_id !== null && this.config.pinned && report.run_id !== this.config.pinned) {
            return;
        }

        const old = this.report;
        const switchedRuns = report.run_id !== old.run_id;

        if (switchedRuns || report.truncated) {
            this.rows.clear();
        }

        if (report.run_id === old.run_id && old.truncated) {
            report = {...report, truncated: true};
        }

        this.report = report;
        this.root.dataset.state = report.state;
        this.element('state').textContent = report.label;
        this.element('icon').className = 'd4p-icon ' + report.icon;
        this.renderProgress(report);
        this.renderDetails(report);
        this.renderActivity(report);
        this.updateControls();

        if (report.state !== old.state || switchedRuns) {
            this.element('announcement').textContent = report.label;
        }
    }

    /** Share the request lifecycle between polling and explicit commands. */
    private async send(operation: Operation): Promise<void> {
        window.clearTimeout(this.timer);

        const request = new AbortController();
        this.request = request;
        const timeout = window.setTimeout(() => request.abort(), requestTimeout);
        const body = new URLSearchParams({
            ...this.config.requests[operation],
            job: this.config.key,
            run: this.config.pinned ?? this.report.run_id ?? '',
            pinned: this.config.pinned ? '1' : '0',
            after: String(this.report.next)
        });

        try {
            const response = await fetch(this.config.endpoint, {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                body,
                signal: request.signal
            });
            const result = await response.json() as AjaxResponse;

            if (this.request !== request || !this.root.isConnected) {
                return;
            }

            if (result.success === false) {
                throw new RequestError(result.data.code, result.data.message);
            }

            if (!response.ok || result.success !== true || result.data.schema !== 1) {
                throw new Error(this.config.strings.unavailable);
            }

            this.blocked = false;
            this.failures = 0;
            this.connectionMessage('');
            this.applyReport(result.data);
        } catch (error) {
            if (this.request !== request || this.listeners.signal.aborted) {
                return;
            }

            const code = error instanceof RequestError ? error.code : '';
            this.blocked = ['signed_out', 'invalid_nonce', 'forbidden', 'unknown_job'].includes(code)
                || (code === 'missing_run' && this.config.pinned !== null);
            this.failures++;

            const message = error instanceof RequestError ? error.message : this.config.strings.disconnected;
            this.connectionMessage(message);
        } finally {
            window.clearTimeout(timeout);

            if (this.request === request && !this.listeners.signal.aborted) {
                this.request = null;
                this.commandPending = false;
                this.updateControls();
                this.schedule();
            }
        }
    }

    /** Poll active and empty panels and drain remaining activity pages before stopping. */
    private shouldPoll(): boolean {
        return !this.blocked && (this.report.more || !this.report.terminal || this.failures > 0);
    }

    /** Schedule a single status read, with bounded backoff after a failed request. */
    private schedule(): void {
        if (!this.shouldPoll() || document.hidden || !this.root.isConnected) {
            return;
        }

        const delay = this.report.more && this.failures === 0
            ? 150
            : Math.min(maxBackoff, pollInterval * (2 ** Math.min(this.failures, 4)));
        this.timer = window.setTimeout(() => void this.refresh(), delay);
    }

    /** Update the connection notice without repeating unchanged live announcements. */
    private connectionMessage(message: string): void {
        const notice = this.element('connection');

        if (notice.textContent !== message) {
            notice.textContent = message;
        }

        notice.hidden = message === '';
    }

    /** Keep the progress element and visible counts in sync. */
    private renderProgress(report: PanelReport): void {
        const progress = this.element('progress');
        const bar = progress.querySelector('progress')!;
        progress.hidden = report.progress === null;
        this.element('count').textContent = report.progress?.text ?? '';
        this.element('percent').textContent = report.progress?.percent_label ?? '';

        if (report.progress?.percent == null) {
            bar.removeAttribute('value');
            bar.hidden = report.terminal;
        } else {
            bar.value = report.progress.percent;
            bar.hidden = false;
        }
    }

    /** Render metrics, times, and messages as text nodes. */
    private renderDetails(report: PanelReport): void {
        const metrics = this.element('metrics');
        metrics.replaceChildren(...report.metrics.map(({label, value}) => {
            const row = document.createElement('div');
            const title = document.createElement('dt');
            const detail = document.createElement('dd');
            title.textContent = label;
            detail.textContent = value;
            row.append(title, detail);
            return row;
        }));
        metrics.hidden = report.metrics.length === 0;

        for (const row of this.root.querySelectorAll<HTMLElement>('[data-job-time]')) {
            const value = report.times[row.dataset.jobTime as TimeKey];
            const time = row.querySelector('time')!;
            time.dateTime = value?.iso ?? '';
            time.textContent = value?.label ?? '';
            row.hidden = !value;
        }

        const messages = this.element('messages');
        messages.replaceChildren(...report.messages.map((message) => {
            const item = document.createElement('li');
            item.textContent = message;
            return item;
        }));
        messages.hidden = report.messages.length === 0;
    }

    /** Deduplicate activity by sequence and retain the newest visible rows. */
    private renderActivity(report: PanelReport): void {
        for (const event of report.events) {
            if (this.rows.has(event.sequence)) {
                continue;
            }

            const row = document.createElement('li');
            const time = document.createElement('time');
            const text = document.createElement('span');
            row.dataset.severity = event.severity;
            time.dateTime = event.time.iso;
            time.textContent = event.time.label;

            if (event.level) {
                const level = document.createElement('strong');
                level.textContent = event.level + ' ';
                text.append(level);
            }

            text.append(event.message);
            row.append(time, text);
            this.rows.set(event.sequence, row);
        }

        const sequences = [...this.rows.keys()].sort((left, right) => right - left);
        const newest = sequences.slice(0, activityLimit);

        for (const sequence of sequences.slice(activityLimit)) {
            this.rows.delete(sequence);
        }

        const events = this.element('events');
        events.replaceChildren(...newest.map((sequence) => this.rows.get(sequence)!));
        this.element('activity').hidden = newest.length === 0 && !report.truncated;
        this.element('truncated').hidden = !report.truncated;
    }

    /** Update action availability and move focus only when the focused control disappears. */
    private updateControls(): void {
        const focused = document.activeElement;
        const results = this.element<HTMLAnchorElement>('results');
        results.hidden = this.blocked || !this.report.results_url;

        if (results.hidden) {
            results.removeAttribute('href');
        } else {
            results.href = this.report.results_url;
        }

        for (const button of this.buttons) {
            const available = this.report.actions.includes(button.dataset.jobAction as Command);
            button.hidden = !available || this.blocked;
            button.setAttribute('aria-disabled', String(this.commandPending));
            button.disabled = false;
        }

        if (focused instanceof HTMLElement && this.root.contains(focused) && focused.hidden) {
            this.refreshButton.focus({preventScroll: true});
        }
    }

    /** Select a required element within this panel's fixed markup. */
    private element<T extends HTMLElement = HTMLElement>(name: string): T {
        return this.root.querySelector<T>('[data-job-' + name + ']')!;
    }
}

/** Mount each panel and dispose its timers and listeners when its host removes it. */
function mountPanels(): void {
    const controllers = new Map<HTMLElement, JobPanelController>();
    const mount = (root: HTMLElement): void => {
        if (controllers.has(root)) {
            return;
        }

        const config = root.querySelector<HTMLScriptElement>('[data-job-config]')?.textContent;

        if (!config) {
            return;
        }

        const data = JSON.parse(config) as PanelConfig;

        if (data.report.schema === 1) {
            const controller = new JobPanelController(root, data);
            controllers.set(root, controller);
            controller.mount();
        }
    };

    document.querySelectorAll<HTMLElement>(selector).forEach(mount);

    new MutationObserver((changes) => {
        for (const [root, controller] of controllers) {
            if (!root.isConnected) {
                controller.dispose();
                controllers.delete(root);
            }
        }

        for (const change of changes) {
            for (const node of change.addedNodes) {
                if (!(node instanceof HTMLElement) || !node.isConnected || (node.closest(selector) && !node.matches(selector))) {
                    continue;
                }

                if (node.matches(selector)) {
                    mount(node);
                }

                node.querySelectorAll<HTMLElement>(selector).forEach(mount);
            }
        }
    }).observe(document.body, {childList: true, subtree: true});
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mountPanels, {once: true});
} else {
    mountPanels();
}
