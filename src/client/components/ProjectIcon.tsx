import { NamedIcon } from '@pterodactyl/sdk';

export default function ProjectIcon({ src }: { src: string | null | undefined }) {
    return src ? (
        <img src={src} alt='' loading='lazy' className='qy:size-9 qy:shrink-0 qy:rounded' />
    ) : (
        <span aria-hidden className='qy:grid qy:size-9 qy:shrink-0 qy:place-items-center qy:rounded qy:bg-muted qy:text-muted-foreground'>
            <NamedIcon name='package' />
        </span>
    );
}
