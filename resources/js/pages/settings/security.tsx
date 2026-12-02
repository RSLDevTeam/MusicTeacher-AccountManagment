import { Head } from '@inertiajs/react';
import Heading from '@/components/heading';
import { edit } from '@/routes/security';

export default function Security() {
    return (
        <>
            <Head title="Security settings" />
            <h1 className="sr-only">Security settings</h1>
            <Heading
                variant="small"
                title="Sign in with RSL"
                description="Your RSL account manages your sign-in, password and multi-factor authentication."
            />
        </>
    );
}

Security.layout = {
    breadcrumbs: [{ title: 'Security settings', href: edit() }],
};
