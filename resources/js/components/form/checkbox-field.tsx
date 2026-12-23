import { useId } from 'react';
import type { ComponentProps } from 'react';
import InputError from '@/components/input-error';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';

type CheckboxFieldProps = ComponentProps<typeof Checkbox> & {
    label: string;
    error?: string;
};

const CheckboxField = ({
    label,
    error,
    id,
    required,
    value = '1',
    ...props
}: CheckboxFieldProps) => {
    const generatedId = useId();
    const checkboxId = id ?? generatedId;
    const errorId = `${checkboxId}-error`;

    return (
        <div className="grid content-center gap-2">
            <div className="flex items-center gap-3">
                <Checkbox
                    {...props}
                    id={checkboxId}
                    value={value}
                    required={required}
                    aria-invalid={error ? true : undefined}
                    aria-describedby={error ? errorId : undefined}
                />
                <Label htmlFor={checkboxId}>
                    {label}
                    {required && (
                        <span aria-hidden="true" className="text-destructive">
                            *
                        </span>
                    )}
                </Label>
            </div>
            <InputError id={errorId} message={error} />
        </div>
    );
};

export { CheckboxField };
