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
import { useState } from 'react';
import { searchQuery, type Content, type SearchResult, type Sort } from '../api';
import type { ChangeRequest } from './ChangeDialog';
import ProjectIcon from './ProjectIcon';

const SORTS: { value: Sort; label: string }[] = [
    { value: 'relevance', label: 'Best match' },
    { value: 'downloads', label: 'Most downloaded' },
    { value: 'updated', label: 'Recently updated' },
    { value: 'newest', label: 'Newest' },
];

const count = new Intl.NumberFormat('en', { notation: 'compact' });

interface Props {
    uuid: string;
    content: Content;
    busy: boolean;
    onRequest: (request: ChangeRequest) => void;
}

export default function Browse({ uuid, content: { platform, items }, busy, onRequest }: Props) {
    const [text, setText] = useState('');
    const [params, setParams] = useState({ query: '', sort: 'relevance' as Sort, page: 1 });
    const search = useDebouncedCallback((query: string) => setParams((current) => ({ ...current, query, page: 1 })), 300);
    const { data, error, isPlaceholderData, isFetching, refetch } = useQuery(searchQuery(uuid, params));
    const installed = new Set(items.map((item) => item.project?.id));

    return (
        <div className='qy:grid qy:gap-4'>
            <div className='qy:flex qy:flex-wrap qy:gap-2'>
                <Input
                    type='search'
                    className='qy:min-w-48 qy:flex-1'
                    aria-label='Search Modrinth'
                    placeholder={`Search ${platform.folder} for ${platform.label} ${platform.minecraft}`}
                    value={text}
                    onChange={(event) => {
                        setText(event.target.value);
                        search(event.target.value.trim());
                    }}
                />
                <div className='qy:w-48'>
                    <Select
                        options={SORTS}
                        value={params.sort}
                        onChange={(sort) => setParams((current) => ({ ...current, sort: sort as Sort, page: 1 }))}
                    />
                </div>
            </div>

            {error ? (
                <Alert type='danger'>
                    <p>{httpErrorToHuman(error)}</p>
                    <Button className='qy:mt-3' size='small' isLoading={isFetching} onClick={() => void refetch()}>
                        Try again
                    </Button>
                </Alert>
            ) : !data ? (
                <Spinner size='large' centered />
            ) : data.items.length === 0 ? (
                <Empty>
                    <EmptyHeader>
                        <EmptyTitle>Nothing found for this server</EmptyTitle>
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
                                onInstall={() => onRequest({ title: `Install ${result.title}`, request: { project: result.id }, project: result.id })}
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
                    by {result.author} · {count.format(result.downloads)} downloads
                </p>
            </div>
            {installed ? (
                <Badge tone='success'>Installed</Badge>
            ) : (
                <Button size='small' disabled={busy} aria-label={`Install ${result.title}`} onClick={onInstall}>
                    Install
                </Button>
            )}
        </ListRow>
    );
}
