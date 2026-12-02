import { Link } from '@inertiajs/react';
import { home } from '@/routes';
import type { AuthLayoutProps } from '@/types';

export default function AuthSimpleLayout({
    children,
    title,
    description,
}: AuthLayoutProps) {
    return (
        <div className="flex min-h-svh flex-col items-center justify-center gap-6 bg-background px-4 py-10 md:px-10">
            <div className="w-full max-w-md">
                <div className="flex flex-col gap-8 rounded-2xl border p-6 sm:p-8">
                    <div className="flex flex-col items-center gap-6">
                        <Link
                            href={home()}
                            className="flex flex-col items-center gap-2 font-medium"
                        >
                            <img
                                src="/brand/musicteacher-logo.webp"
                                alt="MusicTeacher.com home"
                                width={1200}
                                height={343}
                                className="h-auto w-56 rounded-md bg-white p-2"
                            />
                        </Link>

                        <div className="space-y-2 text-center">
                            <h1 className="text-[1.75rem] leading-tight font-[650] tracking-tight">
                                {title}
                            </h1>
                            <p className="text-center text-sm text-muted-foreground">
                                {description}
                            </p>
                        </div>
                    </div>
                    {children}
                </div>
            </div>
        </div>
    );
}
