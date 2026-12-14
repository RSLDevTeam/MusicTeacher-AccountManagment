import { Head, usePage } from '@inertiajs/react';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { cognito } from '@/routes/settings';

export default function Cognito() {
    const { cognitoAdministration } = usePage().props;
    const settings = cognitoAdministration?.settings;
    const roleSetup = cognitoAdministration?.roleSetup;

    return (
        <>
            <Head title="Cognito settings" />

            <section className="space-y-4">
                <Heading variant="small" title="Cognito" />

                <div className="flex flex-wrap gap-3">
                    {settings && (
                        <Button asChild variant="outline">
                            <a href={settings.url}>
                                {settings.pending
                                    ? 'Review Cognito settings'
                                    : 'Edit Cognito settings'}
                            </a>
                        </Button>
                    )}

                    {roleSetup && (
                        <Button asChild variant="outline">
                            <a href={roleSetup.url}>
                                {roleSetup.pending
                                    ? 'Review Cognito role mapping'
                                    : 'Edit Cognito role mapping'}
                            </a>
                        </Button>
                    )}
                </div>
            </section>
        </>
    );
}

Cognito.layout = {
    breadcrumbs: [{ title: 'Cognito settings', href: cognito() }],
};
