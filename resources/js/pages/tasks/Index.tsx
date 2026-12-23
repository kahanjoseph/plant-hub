import { Form } from "@inertiajs/react";
import { CheckboxField } from "@/components/form/checkbox-field";
import { InputField } from "@/components/form/input-field";

type Task = {
    'completed_at': number | null,
    'name': string,
    'description': string | null,
    'importance': number | null,
    'one_time': boolean,
}

const TaskIndex = ({
    tasks
}: { tasks: Task[] }) => {
    return (
        <div>
            <Form action="/tasks" method="post" className="container mx-auto gap-4 grid grid-cols-2">
                <InputField type="text" name="name" label="name" required />
                <InputField type="text" name="description" label="description" />
                <InputField type="number" name="importance" label="importance" />
                <CheckboxField name="one_time" label="One Time" />
                <button type="submit">Create User</button>
            </Form>
            <pre>{JSON.stringify(tasks, null, 2)}</pre>
        </div>
    )
}
export default TaskIndex