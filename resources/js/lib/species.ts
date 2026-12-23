export type Guess = { label: string; score: number };

/** SpeciesNet labels run from an id through the taxonomy to a common name, for example "id;mammalia;…;white-tailed deer". */
export function speciesName(label: string) {
    const name = label.split(';').filter(Boolean).at(-1) ?? label;

    return name === 'blank' ? 'empty' : name;
}

export function percent(score: number) {
    return `${Math.round(score * 100)}%`;
}
