import { useLocale } from '../text';

export default function PublishedOn({ date }: { date: string }) {
    const locale = useLocale();
    return <span className='qy:shrink-0 qy:text-muted-foreground'>{new Intl.DateTimeFormat(locale, { dateStyle: 'medium' }).format(new Date(date))}</span>;
}
