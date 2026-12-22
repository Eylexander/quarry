import {
    Alert,
    Badge,
    Button,
    Empty,
    EmptyHeader,
    EmptyTitle,
    Input,
    ListRow,
    PaginationFooter,
    Select,
    Spinner,
    httpErrorToHuman,
    useDebouncedCallback,
} from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { useId, useState, type ReactNode } from 'react';
import type { SearchParams, SearchResult, Sort, Source, searchQuery } from '../api';
import { useLocale, useText } from '../text';
import DownloadLink from './DownloadLink';
import ProjectIcon from './ProjectIcon';

const SORTS: Sort[] = ['relevance', 'downloads', 'updated', 'newest'];

interface Props {
    placeholder: string;
    sources?: Source[];
    query: (params: SearchParams) => ReturnType<typeof searchQuery>;
    installed: Set<string | undefined>;
    busy: boolean;
    onInstall: (result: SearchResult) => void;
    nothing: string;
    /** More controls next to the search. */
    children?: ReactNode;
}

/** Searches Modrinth, or CurseForge, and offers to install what is found. */
export default function ProjectSearch({ placeholder, sources = [], query, installed, busy, onInstall, nothing, children }: Props) {
    const t = useText();
    const id = useId();
    const [text, setText] = useState('');
    const [params, setParams] = useState<SearchParams>({ query: '', sort: 'relevance', page: 1 });
    const search = useDebouncedCallback((words: string) => setParams((current) => ({ ...current, query: words, page: 1 })), 300);
    const { data, error, isPlaceholderData, isFetching, refetch } = useQuery(query(params));

    return (
        <div className='qy:grid qy:gap-4'>
            <div className='qy:flex qy:flex-wrap qy:items-center qy:gap-2'>
                <Input
                    type='search'
                    className='qy:min-w-48 qy:flex-1'
                    aria-label={t('browse.label', { source: t(`sources.${params.source ?? 'modrinth'}`) })}
                    placeholder={placeholder}
                    value={text}
                    onChange={(event) => {
                        setText(event.target.value);
                        search(event.target.value.trim());
                    }}
                />
                {sources.length > 1 && (
                    <div className='qy:w-40'>
                        <label htmlFor={`${id}-source`} className='qy:sr-only'>
                            {t('browse.source')}
                        </label>
                        <Select
                            id={`${id}-source`}
                            options={sources.map((value) => ({ value, label: t(`sources.${value}`) }))}
                            value={params.source ?? 'modrinth'}
                            onChange={(source) => setParams((current) => ({ ...current, source: source as Source, page: 1 }))}
                        />
                    </div>
                )}
                <div className='qy:w-48'>
                    <label htmlFor={`${id}-sort`} className='qy:sr-only'>
                        {t('browse.sort')}
                    </label>
                    <Select
                        id={`${id}-sort`}
                        options={SORTS.map((value) => ({ value, label: t(`browse.${value}`) }))}
                        value={params.sort}
                        onChange={(sort) => setParams((current) => ({ ...current, sort: sort as Sort, page: 1 }))}
                    />
                </div>
                {children}
            </div>

            {error ? (
                <Alert type='danger'>
                    <p>{httpErrorToHuman(error)}</p>
                    <Button className='qy:mt-3' size='small' isLoading={isFetching} onClick={() => void refetch()}>
                        {t('try_again')}
                    </Button>
                </Alert>
            ) : !data ? (
                <Spinner size='large' centered />
            ) : data.items.length === 0 ? (
                <Empty>
                    <EmptyHeader>
                        <EmptyTitle>{nothing}</EmptyTitle>
                    </EmptyHeader>
                </Empty>
            ) : (
                <>
                    <ul className={`qy:grid qy:gap-2 ${isPlaceholderData ? 'qy:opacity-60' : ''}`}>
                        {data.items.map((result) => (
                            <Result
                                key={result.id}
                                result={result}
                                installed={installed.has(result.id)}
                                busy={busy}
                                onInstall={() => onInstall(result)}
                            />
                        ))}
                    </ul>
                    <PaginationFooter
                        pagination={{
                            total: data.total,
                            count: data.items.length,
                            perPage: data.per_page,
                            currentPage: data.page,
                            totalPages: Math.min(500, Math.ceil(data.total / data.per_page)),
                        }}
                        onPageSelect={(page) => setParams((current) => ({ ...current, page }))}
                    />
                </>
            )}
        </div>
    );
}

function Result({ result, installed, busy, onInstall }: { result: SearchResult; installed: boolean; busy: boolean; onInstall: () => void }) {
    const t = useText();
    const locale = useLocale();
    return (
        <ListRow as='li' className='qy:items-center qy:gap-3 qy:px-3 qy:py-2'>
            <ProjectIcon src={result.icon} />
            <div className='qy:min-w-0 qy:flex-1'>
                <ListRow.Title className='qy:truncate qy:text-base'>
                    <a href={result.url} target='_blank' rel='noreferrer' className='qy:hover:underline'>
                        {result.title}
                    </a>
                </ListRow.Title>
                <ListRow.Description className='qy:line-clamp-2'>{result.description}</ListRow.Description>
                <p className='qy:truncate qy:text-xs qy:text-muted-foreground'>
                    {t('browse.by', { author: result.author, downloads: new Intl.NumberFormat(locale, { notation: 'compact' }).format(result.downloads) })}
                </p>
            </div>
            {installed ? (
                <Badge tone='success'>{t('installed')}</Badge>
            ) : result.blocked ? (
                <DownloadLink url={result.url} label={t('browse.manual_named', { title: result.title })} help={t('browse.manual_help')}>
                    {t('browse.manual')}
                </DownloadLink>
            ) : (
                <Button size='small' disabled={busy} aria-label={t('install_named', { title: result.title })} onClick={onInstall}>
                    {t('install')}
                </Button>
            )}
        </ListRow>
    );
}
