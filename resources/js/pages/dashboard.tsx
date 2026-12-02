import { Head, Link } from '@inertiajs/react';
import { ArrowUpRight, Settings, ShieldCheck, UserRound } from 'lucide-react';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { dashboard } from '@/routes';
import { edit as editProfile } from '@/routes/profile';
import { edit as editSecurity } from '@/routes/security';
import { edit as editAppearance } from '@/routes/appearance';

const accountLinks = [
    {
        title: 'Profile',
        description: 'Keep your name and email address up to date.',
        href: editProfile(),
        icon: UserRound,
    },
    {
        title: 'Security',
        description:
            'Manage your password, two-factor authentication and passkeys.',
        href: editSecurity(),
        icon: ShieldCheck,
    },
    {
        title: 'Appearance',
        description: 'Choose the display settings that work for you.',
        href: editAppearance(),
        icon: Settings,
    },
];

export default function Dashboard() {
    return (
        <>
            <Head title="Dashboard" />
            <div className="flex min-w-0 flex-1 flex-col gap-8 px-4 py-8 md:px-8 lg:px-10">
                <div className="flex flex-wrap items-start justify-between gap-4 border-b pb-8">
                    <Heading
                        as="h1"
                        title="Dashboard"
                        description="Welcome to your MusicTeacher.com account."
                    />
                    <Button asChild>
                        <Link href={editProfile()}>Manage profile</Link>
                    </Button>
                </div>

                <section aria-labelledby="account-heading">
                    <h2 id="account-heading" className="text-xl font-semibold">
                        Your account
                    </h2>
                    <p className="mt-2 text-muted-foreground">
                        Your details, security and preferences, all in one
                        place.
                    </p>
                    <div className="mt-6 divide-y border-y">
                        {accountLinks.map(
                            ({ title, description, href, icon: Icon }) => (
                                <Link
                                    key={title}
                                    href={href}
                                    className="group flex items-start gap-4 rounded-md px-3 py-6 transition-colors hover:bg-secondary focus-visible:bg-secondary sm:items-center"
                                >
                                    <span className="flex size-11 shrink-0 items-center justify-center rounded-lg bg-secondary">
                                        <Icon
                                            className="size-5"
                                            aria-hidden="true"
                                        />
                                    </span>
                                    <span className="min-w-0 flex-1">
                                        <span className="block font-semibold group-hover:underline">
                                            {title}
                                        </span>
                                        <span className="mt-1 block text-sm text-muted-foreground">
                                            {description}
                                        </span>
                                    </span>
                                    <ArrowUpRight
                                        className="mt-3 size-5 shrink-0 text-muted-foreground sm:mt-0"
                                        aria-hidden="true"
                                    />
                                </Link>
                            ),
                        )}
                    </div>
                </section>

                <section
                    className="flex flex-wrap items-center justify-between gap-6 rounded-xl bg-secondary p-6"
                    aria-labelledby="website-heading"
                >
                    <div>
                        <h2
                            id="website-heading"
                            className="text-xl font-semibold"
                        >
                            Make room for music.
                        </h2>
                        <p className="mt-2 text-muted-foreground">
                            Explore the MusicTeacher.com teacher registry.
                        </p>
                    </div>
                    <Button variant="outline" asChild>
                        <a href="https://musicteacher.com">
                            Visit MusicTeacher.com{' '}
                            <ArrowUpRight aria-hidden="true" />
                        </a>
                    </Button>
                </section>
            </div>
        </>
    );
}

Dashboard.layout = {
    breadcrumbs: [{ title: 'Dashboard', href: dashboard() }],
};
