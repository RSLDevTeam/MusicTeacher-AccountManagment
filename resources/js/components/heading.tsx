export default function Heading({
    title,
    description,
    variant = 'default',
    as: Tag = 'h2',
}: {
    title: string;
    description?: string;
    variant?: 'default' | 'small';
    as?: 'h1' | 'h2';
}) {
    return (
        <header className={variant === 'small' ? '' : 'mb-8 space-y-2'}>
            <Tag
                className={
                    variant === 'small'
                        ? 'mb-2 text-xl font-semibold'
                        : 'text-[1.75rem] leading-tight font-[650] tracking-tight sm:text-[2rem]'
                }
            >
                {title}
            </Tag>
            {description && (
                <p className="text-sm text-muted-foreground">{description}</p>
            )}
        </header>
    );
}
