import { Head, Link, router } from '@inertiajs/react';
import { CalendarDays } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Calendar } from '@/components/ui/calendar';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { localInput } from '@/lib/archive-review';
import { percent, speciesName } from '@/lib/species';
import type { Guess } from '@/lib/species';
import { trainingPhoto, trainingPhotos } from '@/routes/deer';

type Photo = {
    file: string;
    observed_at: string;
    species: string;
    deer_score: number;
    guesses: Guess[];
};
type Filters = {
    species: string | null;
    date: string | null;
    from: string | null;
    to: string | null;
};
type Props = {
    photos: {
        data: Photo[];
        total: number;
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    species: { name: string; count: number }[];
    filters: Filters;
    timezone: string;
};

const ALL_SPECIES = 'all';
const noFilters: Filters = { species: null, date: null, from: null, to: null };
const displayDay = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium' });

export default function TrainingPhotos({
    photos,
    species,
    filters: appliedFilters,
    timezone,
}: Props) {
    const [filters, setFilters] = useState(appliedFilters);
    const [datePickerOpen, setDatePickerOpen] = useState(false);
    const [opened, setOpened] = useState<Photo>();
    const day = filters.date ? new Date(`${filters.date}T00:00`) : undefined;
    const isFiltered = Object.values(filters).some(Boolean);
    const overnight =
        !!filters.from && !!filters.to && filters.from > filters.to;
    const photoTime = new Intl.DateTimeFormat(undefined, {
        dateStyle: 'medium',
        timeStyle: 'medium',
        timeZone: timezone,
    });

    function applyFilters(next: Filters) {
        setFilters(next);
        router.get(
            trainingPhotos.url(),
            Object.fromEntries(
                Object.entries(next).filter(([, value]) => value),
            ),
            { preserveState: true, preserveScroll: true, replace: true },
        );
    }

    return (
        <div className="mx-auto flex w-full max-w-7xl flex-col gap-6 p-5 md:p-8">
            <Head title="Training photos" />
            <header>
                <h1 className="text-3xl font-semibold tracking-tight">
                    Training photos
                </h1>
                <p className="text-muted-foreground">
                    Species are the model’s guesses, so some are wrong.
                </p>
            </header>

            <div className="flex flex-wrap items-end gap-3">
                <div className="grid gap-2">
                    <Label htmlFor="species">Species</Label>
                    <Select
                        value={filters.species ?? ALL_SPECIES}
                        onValueChange={(value) =>
                            applyFilters({
                                ...filters,
                                species: value === ALL_SPECIES ? null : value,
                            })
                        }
                    >
                        <SelectTrigger id="species" className="w-56">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value={ALL_SPECIES}>
                                All species
                            </SelectItem>
                            {species.map(({ name, count }) => (
                                <SelectItem key={name} value={name}>
                                    {name} ({count})
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="date">Date</Label>
                    <Popover
                        open={datePickerOpen}
                        onOpenChange={setDatePickerOpen}
                    >
                        <PopoverTrigger asChild>
                            <Button id="date" variant="outline">
                                <CalendarDays />
                                {day ? displayDay.format(day) : 'Any date'}
                            </Button>
                        </PopoverTrigger>
                        <PopoverContent className="w-auto p-0" align="start">
                            <Calendar
                                mode="single"
                                defaultMonth={day}
                                selected={day}
                                disabled={{ after: new Date() }}
                                onSelect={(selected) => {
                                    setDatePickerOpen(false);
                                    applyFilters({
                                        ...filters,
                                        date: selected
                                            ? localInput(selected).slice(0, 10)
                                            : null,
                                    });
                                }}
                            />
                        </PopoverContent>
                    </Popover>
                </div>
                <div className="flex gap-3">
                    {(['from', 'to'] as const).map((field) => (
                        <div key={field} className="grid gap-2">
                            <Label htmlFor={field}>
                                {field === 'from' ? 'From' : 'To'}
                            </Label>
                            <Input
                                id={field}
                                type="time"
                                className="w-auto"
                                value={filters[field] ?? ''}
                                onChange={(event) =>
                                    applyFilters({
                                        ...filters,
                                        [field]: event.target.value || null,
                                    })
                                }
                            />
                        </div>
                    ))}
                </div>
                {isFiltered && (
                    <Button
                        variant="ghost"
                        onClick={() => applyFilters(noFilters)}
                    >
                        Clear filters
                    </Button>
                )}
            </div>

            <p className="text-sm text-muted-foreground" aria-live="polite">
                {photos.total.toLocaleString()}{' '}
                {photos.total === 1 ? 'photo' : 'photos'}
                {overnight && ', running past midnight into the next morning'}
            </p>

            {photos.data.length > 0 && (
                <ul className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                    {photos.data.map((photo) => (
                        <li key={photo.file}>
                            <button
                                type="button"
                                className="flex w-full flex-col gap-2 rounded-md text-left text-sm outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
                                onClick={() => setOpened(photo)}
                            >
                                <img
                                    src={trainingPhoto.url(photo.file)}
                                    alt=""
                                    loading="lazy"
                                    className="aspect-video w-full rounded-md bg-muted object-cover"
                                />
                                <span className="flex w-full justify-between gap-3">
                                    <span className="font-medium">
                                        {photo.species}
                                    </span>
                                    <span className="text-muted-foreground tabular-nums">
                                        {percent(
                                            photo.species === 'Possible deer'
                                                ? photo.deer_score
                                                : (photo.guesses[0]?.score ??
                                                      0),
                                        )}
                                    </span>
                                </span>
                                <span className="text-muted-foreground">
                                    {photoTime.format(
                                        new Date(photo.observed_at),
                                    )}
                                </span>
                            </button>
                        </li>
                    ))}
                </ul>
            )}

            {photos.last_page > 1 && (
                <nav
                    aria-label="Photo pages"
                    className="flex items-center gap-3"
                >
                    {photos.prev_page_url && (
                        <Button asChild variant="outline">
                            <Link href={photos.prev_page_url}>Newer</Link>
                        </Button>
                    )}
                    {photos.next_page_url && (
                        <Button asChild variant="outline">
                            <Link href={photos.next_page_url}>Older</Link>
                        </Button>
                    )}
                    <span className="text-sm text-muted-foreground">
                        Page {photos.current_page} of {photos.last_page}
                    </span>
                </nav>
            )}

            <Dialog
                open={!!opened}
                onOpenChange={(open) => !open && setOpened(undefined)}
            >
                {opened && (
                    <DialogContent className="sm:max-w-4xl">
                        <DialogTitle>{opened.species}</DialogTitle>
                        <DialogDescription>
                            {photoTime.format(new Date(opened.observed_at))}
                        </DialogDescription>
                        <img
                            src={trainingPhoto.url(opened.file)}
                            alt={`Camera photo, model guess: ${opened.species}`}
                            className="aspect-video w-full rounded-md bg-muted object-contain"
                        />
                        <ul className="text-sm">
                            {opened.guesses.map(({ label, score }) => (
                                <li
                                    key={label}
                                    className="flex justify-between gap-3"
                                >
                                    <span className="first-letter:uppercase">
                                        {speciesName(label)}
                                    </span>
                                    <span className="tabular-nums">
                                        {percent(score)}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </DialogContent>
                )}
            </Dialog>
        </div>
    );
}
