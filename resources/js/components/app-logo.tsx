export default function AppLogo() {
    return (
        <>
            <img
                src="/brand/musicteacher-square.webp"
                alt=""
                width={32}
                height={32}
                className="size-8 shrink-0 object-contain"
            />
            <div className="grid min-w-0 text-left group-data-[collapsible=icon]:hidden">
                <span className="text-sm font-semibold tracking-tight">
                    MusicTeacher.com
                </span>
                <span className="text-sm text-muted-foreground">
                    Account management
                </span>
            </div>
        </>
    );
}
