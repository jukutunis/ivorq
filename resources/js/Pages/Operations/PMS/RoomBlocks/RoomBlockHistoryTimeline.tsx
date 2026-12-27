type ObservedState = {
    room_id: string;
    block_type: string;
    status: string;
    reason: string | null;
    start_at: string;
    end_at: string | null;
    released_at: string | null;
    released_by: string | null;
};

type Observation = {
    revision: string;
    operation: 'create' | 'update' | 'release' | 'expire' | 'expire_overdue';
    recorded_at: string;
    actor_id: string;
    before: ObservedState | null;
    after: ObservedState;
};

export type RoomBlockHistory = {
    status: 'unobserved' | 'legacy_origin' | 'observed_consistent' | 'inconsistent' | 'display_limit';
    entries: Observation[];
    issues: string[];
    historical_completeness_verified: false;
};

const statusPresentation: Record<RoomBlockHistory['status'], { heading: string; explanation: string; style: string }> = {
    observed_consistent: {
        heading: 'Observed history matches current record',
        explanation: 'The retained changes agree with the current block. Earlier or unobserved changes are not certified.',
        style: 'bg-emerald-50 border-emerald-200 text-emerald-900',
    },
    legacy_origin: {
        heading: 'Earlier history not recorded',
        explanation: 'This block existed before its first retained observation. Only the recorded changes are shown.',
        style: 'bg-amber-50 border-amber-200 text-amber-900',
    },
    unobserved: {
        heading: 'No observed changes',
        explanation: 'No lifecycle changes have been recorded for this block. Its earlier history is unknown.',
        style: 'bg-slate-50 border-slate-200 text-slate-800',
    },
    inconsistent: {
        heading: 'History requires review',
        explanation: 'The observed records cannot be reconciled with the current source. Do not treat them as a complete history.',
        style: 'bg-rose-50 border-rose-200 text-rose-900',
    },
    display_limit: {
        heading: 'History exceeds display limit',
        explanation: 'More than 500 observations exist. No partial timeline is shown.',
        style: 'bg-amber-50 border-amber-200 text-amber-900',
    },
};

const operationLabels: Record<Observation['operation'], string> = {
    create: 'Block created',
    update: 'Block amended',
    release: 'Block released',
    expire: 'Block expired',
    expire_overdue: 'Overdue block expired',
};

const issueLabels: Record<string, string> = {
    broken_chain: 'A retained change does not match the preceding observed state.',
    current_state_mismatch: 'The latest observation differs from the current block.',
    property_revision_gap: 'A gap exists in the Property observation sequence.',
    invalid_observation: 'One or more observed records could not be validated.',
    invalid_current_state: 'The current lifecycle state could not be validated.',
    unscoped_room: 'One or more historical room references could not be verified.',
};

const fields: { key: keyof ObservedState; label: string }[] = [
    { key: 'room_id', label: 'Room ID' },
    { key: 'block_type', label: 'Block type' },
    { key: 'status', label: 'Status' },
    { key: 'reason', label: 'Reason' },
    { key: 'start_at', label: 'Scheduled start (stored)' },
    { key: 'end_at', label: 'Scheduled end (stored)' },
    { key: 'released_at', label: 'Release time (stored)' },
    { key: 'released_by', label: 'Release actor ID' },
];

const enumLabels: Record<string, string> = {
    active: 'Active', partially_used: 'Partially used', released: 'Released', expired: 'Expired',
    out_of_order: 'Out of order', out_of_service: 'Out of service', maintenance: 'Maintenance',
    cleaning: 'Cleaning', reserved: 'Reserved', staff_use: 'Staff use', other: 'Other',
};

function formatValue(value: string | null | undefined): string {
    return value == null ? '—' : (enumLabels[value] ?? value);
}

function ObservationItem({ entry }: { entry: Observation }) {
    const changed = fields.filter(({ key }) => entry.before === null || entry.before[key] !== entry.after[key]);
    return (
        <li className="relative border-l-2 border-slate-200 pl-5 pb-5 last:pb-0">
            <span aria-hidden="true" className="absolute -left-[7px] top-4 h-3 w-3 rounded-full border-2 border-white bg-blue-600 ring-1 ring-blue-200" />
            <details className="rounded-lg border border-slate-200 bg-white">
                <summary className="cursor-pointer px-4 py-3 rounded-lg focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600">
                    <span className="inline-flex flex-wrap items-center gap-x-3 gap-y-1 align-middle">
                        <span className="font-medium text-sm text-slate-900">{operationLabels[entry.operation]}</span>
                        <span className="text-xs text-slate-500">Revision {entry.revision}</span>
                        <time dateTime={entry.recorded_at} className="text-xs text-slate-600">
                            {entry.recorded_at.replace('T', ' ').replace('+00:00', ' UTC')}
                        </time>
                        <span className="text-xs rounded-full bg-blue-50 px-2 py-0.5 text-blue-800">
                            {entry.before ? formatValue(entry.before.status) + ' → ' : ''}{formatValue(entry.after.status)}
                        </span>
                    </span>
                </summary>
                <div className="border-t border-slate-100 px-4 py-4">
                    <p className="text-xs text-slate-600 mb-3 break-all">
                        Actor ID: <span className="font-mono">{entry.actor_id}</span>
                    </p>
                    {entry.before === null && <p className="mb-3 text-xs text-slate-500">No previous observation for this creation.</p>}
                    <dl className="space-y-3">
                        {changed.map(({ key, label }) => (
                            <div key={key} className="grid grid-cols-1 gap-1 sm:grid-cols-3 sm:gap-3 text-sm">
                                <dt className="font-medium text-slate-700">{label}</dt>
                                <dd className="break-all text-slate-500"><span className="block text-[11px] uppercase tracking-wide">Before</span>{formatValue(entry.before?.[key])}</dd>
                                <dd className="break-all text-slate-900"><span className="block text-[11px] uppercase tracking-wide text-slate-500">After</span>{formatValue(entry.after[key])}</dd>
                            </div>
                        ))}
                    </dl>
                </div>
            </details>
        </li>
    );
}

export default function RoomBlockHistoryTimeline({ history }: { history: RoomBlockHistory }) {
    const presentation = statusPresentation[history.status];
    const issueText = history.issues.map((issue) => issueLabels[issue]).filter(Boolean);
    return (
        <section className="bg-white rounded-lg shadow p-4 sm:p-6 mb-6" aria-labelledby="room-block-history-title">
            <div className="flex flex-wrap items-center justify-between gap-2 mb-4">
                <h2 id="room-block-history-title" className="text-sm font-semibold text-gray-500 uppercase tracking-wider">Room Block History</h2>
                <span className="text-xs text-gray-500">{history.entries.length} observed {history.entries.length === 1 ? 'change' : 'changes'}</span>
            </div>
            <div className={`rounded-lg border px-4 py-3 mb-4 ${presentation.style}`} role="status">
                <p className="font-semibold text-sm">{presentation.heading}</p>
                <p className="text-xs mt-1">{presentation.explanation}</p>
                {issueText.length > 0 && (
                    <ul className="mt-2 list-disc pl-4 text-xs">{issueText.map((text) => <li key={text}>{text}</li>)}</ul>
                )}
            </div>
            {history.entries.length > 0 && (
                <ol className="ml-2" aria-label="Observed lifecycle changes">
                    {history.entries.map((entry) => <ObservationItem key={entry.revision} entry={entry} />)}
                </ol>
            )}
            <p className="text-xs text-slate-500 mt-4">Observation time is UTC. Stored schedule and release values are not certified room availability intervals.</p>
        </section>
    );
}
