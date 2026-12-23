import { useId } from 'react';
import type { ComponentProps } from 'react';
import InputError from '@/components/input-error';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type InputFieldProps = ComponentProps<typeof Input> & {
    label: string;
    error?: string;
};

const InputField = ({
    label,
    error,
    id,
    required,
    ...props
}: InputFieldProps) => {
    const generatedId = useId();
    const inputId = id ?? generatedId;
    const errorId = `${inputId}-error`;

    return (
        <div className="grid gap-2">
            <Label htmlFor={inputId}>
                {label}
                {required && (
                    <span aria-hidden="true" className="text-destructive">
                        *
                    </span>
                )}
            </Label>
            <Input
                {...props}
                id={inputId}
                required={required}
                aria-invalid={error ? true : undefined}
                aria-describedby={error ? errorId : undefined}
            />
            <InputError id={errorId} message={error} />
        </div>
    );
}
export {InputField}