import { Link } from '@inertiajs/react';

export default function Plants({ plants }: { plants: any[] }) {
    return (
        <div>
            <h1>Plants</h1>
            <ul>
                {plants.map((plant) => (
                    <li key={plant.id}>
                        <Link href={`/plants/${plant.id}`}>{plant.name}</Link>
                    </li>
                ))}
            </ul>
        </div>
    );
}
