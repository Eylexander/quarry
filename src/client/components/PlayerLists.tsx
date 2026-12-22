import { Alert, Button, Card, Input, Spinner, httpErrorToHuman } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { useId, useState, type FormEvent } from 'react';
import { playersQuery, useChangePlayers, type ListId, type Players } from '../api';
import { useText } from '../text';

const LISTS: { id: ListId; file: string }[] = [
    { id: 'whitelist', file: 'whitelist.json' },
    { id: 'operators', file: 'ops.json' },
    { id: 'bans', file: 'banned-players.json' },
    { id: 'ip-bans', file: 'banned-ips.json' },
];

export default function PlayerLists({ uuid }: { uuid: string }) {
    const t = useText();
    const { data, error, isFetching, refetch } = useQuery(playersQuery(uuid));
    if (error && !data) {
        return (
            <Alert type='danger' title={t('players.failed')}>
                <p>{httpErrorToHuman(error)}</p>
                <Button className='qy:mt-3' size='small' isLoading={isFetching} onClick={() => void refetch()}>
                    {t('try_again')}
                </Button>
            </Alert>
        );
    }

    return data ? (
        <div className='qy:grid qy:items-start qy:gap-4 qy:lg:grid-cols-2'>
            {LISTS.map((list) => (
                <PlayerList key={list.id} uuid={uuid} list={list} players={data} />
            ))}
        </div>
    ) : (
        <Spinner centered />
    );
}

function PlayerList({ uuid, list, players }: { uuid: string; list: (typeof LISTS)[number]; players: Players }) {
    const t = useText();
    const id = useId();
    const [name, setName] = useState('');
    const [reason, setReason] = useState('');
    const change = useChangePlayers(uuid, list.id);
    const entries = players.lists[list.id];
    const isBan = list.id === 'bans' || list.id === 'ip-bans';
    const nameLabel = t(list.id === 'ip-bans' ? 'players.address' : 'players.name');

    const add = (event: FormEvent) => {
        event.preventDefault();
        const input = { name: name.trim(), ...(isBan && reason.trim() !== '' && { reason: reason.trim() }) };
        change.mutate(
            { add: input },
            {
                onSuccess: () => {
                    setName('');
                    setReason('');
                },
            },
        );
    };

    return (
        <section aria-labelledby={id}>
            <Card title={<h2 id={id} className='qy:font-medium'>{t(`players.${list.id}`)}</h2>} bodyClassName='qy:grid qy:gap-3 qy:text-sm'>
                {entries === null ? (
                    <p>{t('players.damaged', { file: list.file })}</p>
                ) : (
                    <>
                        {list.id === 'whitelist' && !players.whitelist_on && <p className='qy:text-muted-foreground'>{t('players.whitelist_off')}</p>}
                        <form onSubmit={add} className='qy:flex qy:flex-wrap qy:gap-2'>
                            <Input className='qy:min-w-32 qy:flex-1' aria-label={nameLabel} placeholder={nameLabel} value={name} onChange={(event) => setName(event.target.value)} />
                            {isBan && (
                                <Input
                                    className='qy:min-w-32 qy:flex-1'
                                    aria-label={t('players.reason')}
                                    placeholder={t('players.reason')}
                                    maxLength={200}
                                    value={reason}
                                    onChange={(event) => setReason(event.target.value)}
                                />
                            )}
                            <Button type='submit' disabled={name.trim() === '' || change.isPending} isLoading={change.isPending && 'add' in change.variables}>
                                {t(isBan ? 'players.ban' : 'players.add')}
                            </Button>
                        </form>
                        {change.error && (
                            <p role='alert' className='qy:text-destructive'>
                                {httpErrorToHuman(change.error)}
                            </p>
                        )}
                        {entries.length === 0 ? (
                            <p className='qy:text-muted-foreground'>{t(`players.${list.id}_empty`)}</p>
                        ) : (
                            <ul className='qy:max-h-80 qy:divide-y qy:divide-border qy:overflow-y-auto'>
                                {entries.map((entry) => (
                                    <li key={entry.name} className='qy:flex qy:items-center qy:gap-3 qy:py-1'>
                                        <div className='qy:min-w-0 qy:flex-1'>
                                            <p className='qy:truncate'>{entry.name}</p>
                                            {entry.reason && <p className='qy:truncate qy:text-muted-foreground'>{entry.reason}</p>}
                                        </div>
                                        <Button.Text
                                            size='small'
                                            aria-label={t('remove_named', { title: entry.name })}
                                            disabled={change.isPending}
                                            onClick={() => change.mutate({ remove: entry.name })}
                                        >
                                            {t('remove')}
                                        </Button.Text>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </>
                )}
            </Card>
        </section>
    );
}
