import type { RecordedInterval } from '@/lib/archive-review';

type Sighting = {
    id: number;
    started_at: string;
    ended_at: string | null;
    confidence: number | null;
    trigger_rule: 'two_at_75' | 'one_at_85_one_at_65' | 'one_at_90' | null;
    review_status: string;
    alert_status: string;
    clip_status: string;
};
type Props = {
    camera: { id: number; name: string } | null;
    canTestCamera: boolean;
    archive: RecordedInterval[] | null;
    sightings: {
        data: Sighting[];
        next_page_url: string | null;
        prev_page_url: string | null;
    } | null;
    clipUsedBytes: number;
    clipBudgetBytes: number;
};

export default function DeerIndex({
    camera,
    canTestCamera,
    archive: recordings,
    sightings,
    clipUsedBytes,
    clipBudgetBytes,
}: Props) {
    return (
        <div>
            <h1>Foobar Page</h1>
            <pre>
                {JSON.stringify(
                    {
                        camera,
                        canTestCamera,
                        recordings,
                        sightings,
                        clipUsedBytes,
                        clipBudgetBytes,
                    },
                    null,
                    2,
                )}
            </pre>
        </div>
    );
}
