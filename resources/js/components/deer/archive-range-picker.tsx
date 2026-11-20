import { CalendarDays } from 'lucide-react';
import { useState } from 'react';
import type { DateRange } from 'react-day-picker';
import { Button } from '@/components/ui/button';
import { Calendar } from '@/components/ui/calendar';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import { lastNight, localInput } from '@/lib/archive-review';
import type { ReviewRange } from '@/lib/archive-review';

const displayDay = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium' });

type Props = {
    available: ReviewRange;
    selected?: ReviewRange;
    onPlay: (range: ReviewRange) => void;
};

function withTime(day: Date, time: string): number {
    const [hour, minute] = time.split(':').map(Number);
    const date = new Date(day);
    date.setHours(hour, minute, 0, 0);
    return date.getTime();
}

export function ArchiveRangePicker({ available, selected, onPlay }: Props) {
    const overnight = lastNight(new Date());
    const initial =
        selected ??
        (available.start < overnight.end && available.end > overnight.start
            ? overnight
            : available);
    const [dates, setDates] = useState<DateRange>({
        from: new Date(initial.start),
        to: new Date(initial.end),
    });
    const [startTime, setStartTime] = useState(
        localInput(new Date(initial.start)).slice(11, 16),
    );
    const [endTime, setEndTime] = useState(
        localInput(new Date(initial.end)).slice(11, 16),
    );
    const [datePickerOpen, setDatePickerOpen] = useState(false);
    const [error, setError] = useState('');

    return (
        <form
            className="flex flex-col items-start gap-3"
            onSubmit={(event) => {
                event.preventDefault();
                if (!dates.from || !dates.to) {
                    setError('Choose a start and end date.');
                    return;
                }
                const start = withTime(dates.from, startTime);
                const end = withTime(dates.to, endTime);
                if (!(end > start)) {
                    setError('Choose an end time after the start time.');
                    return;
                }
                setError('');
                onPlay({ start, end });
            }}
        >
            <div className="flex flex-wrap items-end gap-3">
                <div className="grid gap-2">
                    <Label htmlFor="archive-dates">Date range</Label>
                    <Popover
                        open={datePickerOpen}
                        onOpenChange={setDatePickerOpen}
                    >
                        <PopoverTrigger asChild>
                            <Button
                                id="archive-dates"
                                type="button"
                                variant="outline"
                            >
                                <CalendarDays />
                                {dates.from
                                    ? dates.to
                                        ? displayDay.formatRange(
                                              dates.from,
                                              dates.to,
                                          )
                                        : displayDay.format(dates.from)
                                    : 'Choose dates'}
                            </Button>
                        </PopoverTrigger>
                        <PopoverContent className="w-auto p-0" align="start">
                            <Calendar
                                mode="range"
                                defaultMonth={
                                    dates.from ?? new Date(available.start)
                                }
                                selected={dates}
                                onSelect={(range) =>
                                    setDates(range ?? { from: undefined })
                                }
                            />
                            <div className="flex justify-end border-t p-2">
                                <Button
                                    type="button"
                                    size="sm"
                                    onClick={() => setDatePickerOpen(false)}
                                >
                                    Done
                                </Button>
                            </div>
                        </PopoverContent>
                    </Popover>
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="archive-start-time">From</Label>
                    <Input
                        id="archive-start-time"
                        type="time"
                        value={startTime}
                        required
                        onChange={(event) => setStartTime(event.target.value)}
                    />
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="archive-end-time">To</Label>
                    <Input
                        id="archive-end-time"
                        type="time"
                        value={endTime}
                        required
                        onChange={(event) => setEndTime(event.target.value)}
                    />
                </div>
                <Button type="submit">Play range</Button>
            </div>
            <div className="flex flex-wrap gap-2">
                <Button
                    type="button"
                    size="sm"
                    variant="secondary"
                    onClick={() => onPlay(overnight)}
                >
                    Last night
                </Button>
                <Button
                    type="button"
                    size="sm"
                    variant="secondary"
                    onClick={() => onPlay(available)}
                >
                    All footage
                </Button>
            </div>
            {error && (
                <p role="alert" className="text-sm text-destructive">
                    {error}
                </p>
            )}
        </form>
    );
}
