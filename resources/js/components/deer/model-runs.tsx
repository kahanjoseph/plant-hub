import { router, usePoll } from '@inertiajs/react';
import { useState } from 'react';
import type { Sighting } from '@/components/deer/sighting-accordion';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { percent } from '@/lib/species';
import { runModel } from '@/routes/deer';

export type ModelRun = {
    model: string;
    status: 'pending' | 'running' | 'ready' | 'failed';
    fps: number | null;
    first_deer_at: string | null;
    deer_confidence: number | null;
    first_person_at: string | null;
    person_confidence: number | null;
};
type Props = { sighting: Sighting; models: Record<string, string> };

const timeFormat = new Intl.DateTimeFormat(undefined, { timeStyle: 'medium' });

function isBusy({ status }: ModelRun) {
    return status === 'pending' || status === 'running';
}

/** How much sooner or later the model saw it than the live detector did, for example "2 sec later". */
function comparedToLive(seenAt: string, liveAt: string) {
    const seconds =
        Math.round((Date.parse(seenAt) - Date.parse(liveAt)) / 100) / 10;
    if (seconds === 0) {
        return 'same time as live';
    }

    return `${Math.abs(seconds)} sec ${seconds > 0 ? 'later' : 'sooner'} than live`;
}

export function ModelRuns({ sighting, models }: Props) {
    const [model, setModel] = useState(Object.keys(models)[0]);
    const runs = sighting.model_runs;
    const busy = runs.some((run) => run.model === model && isBusy(run));

    return (
        <section className="flex flex-col gap-3">
            <h3 className="font-medium">Try a model on this clip</h3>
            {sighting.clip_status === 'ready' && (
                <div className="flex flex-wrap gap-2">
                    <Select value={model} onValueChange={setModel}>
                        <SelectTrigger className="w-64" aria-label="Model">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {Object.entries(models).map(([key, name]) => (
                                <SelectItem key={key} value={key}>
                                    {name}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <Button
                        variant="outline"
                        disabled={busy}
                        onClick={() =>
                            router.post(
                                runModel.url(sighting.id),
                                { model },
                                { preserveScroll: true, preserveState: true },
                            )
                        }
                    >
                        Run
                    </Button>
                </div>
            )}
            {runs.some(isBusy) && <RefreshWhileRunning />}
            {runs.length > 0 && (
                <ul className="divide-y rounded-md border">
                    {runs.map((run) => (
                        <li
                            key={run.model}
                            className="flex flex-col gap-1 px-4 py-3"
                        >
                            <span className="flex flex-wrap justify-between gap-x-4">
                                <span className="font-medium">
                                    {models[run.model] ?? run.model}
                                </span>
                                {run.status === 'ready' && run.fps !== null && (
                                    <span className="text-muted-foreground tabular-nums">
                                        {run.fps.toFixed(1)} frames per second
                                    </span>
                                )}
                            </span>
                            <RunResult run={run} sighting={sighting} />
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

function RefreshWhileRunning() {
    usePoll(3000, { only: ['sightings'] });

    return null;
}

function RunResult({ run, sighting }: { run: ModelRun; sighting: Sighting }) {
    if (isBusy(run)) {
        return (
            <span className="flex items-center gap-2 text-muted-foreground">
                <Spinner />
                {run.status === 'pending' ? 'Waiting to start' : 'Running'}
            </span>
        );
    }
    if (run.status === 'failed') {
        return <span className="text-destructive">The run failed.</span>;
    }

    const liveAt = sighting.frames[0]?.observed_at;
    const seen = [
        ['deer', 'Deer', run.first_deer_at, run.deer_confidence],
        ['person', 'Person', run.first_person_at, run.person_confidence],
    ] as const;

    return seen.map(([kind, name, at, confidence]) => (
        <span key={kind} className="text-muted-foreground">
            {at
                ? `${name} at ${timeFormat.format(new Date(at))}`
                : `${name} not seen`}
            {at &&
                liveAt &&
                kind === sighting.kind &&
                `, ${comparedToLive(at, liveAt)}`}
            {confidence !== null && ` · best ${percent(confidence)}`}
        </span>
    ));
}
