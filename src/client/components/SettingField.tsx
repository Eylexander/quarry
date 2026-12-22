import { Input, NumberInput, Select, Switch, TextArea } from '@pterodactyl/sdk';
import type { Setting } from '../api';
import { useText } from '../text';
import SecretField from './SecretField';

interface Props {
    setting: Setting;
    value: string;
    disabled: boolean;
    onChange: (value: string) => void;
}

export default function SettingField({ setting, value, disabled, onChange }: Props) {
    const t = useText();
    const id = `quarry-${setting.key}`;
    const help = setting.managed ? t('form.managed') : setting.help;

    return (
        <div className='qy:grid qy:items-center qy:gap-x-6 qy:gap-y-2 qy:py-3 qy:sm:grid-cols-[1fr_minmax(0,22rem)]'>
            <div>
                <label htmlFor={id} title={setting.key} className='qy:text-sm qy:font-medium qy:break-words'>
                    {setting.label}
                </label>
                {help && (
                    <p id={`${id}-help`} className='qy:text-sm qy:text-muted-foreground'>
                        {help}
                    </p>
                )}
            </div>
            <Control {...{ setting, value, onChange, id }} disabled={disabled || setting.managed} describedBy={help ? `${id}-help` : undefined} />
        </div>
    );
}

function Control({ setting, value, disabled, onChange, id, describedBy }: Props & { id: string; describedBy: string | undefined }) {
    const common = { id, disabled, 'aria-describedby': describedBy };
    switch (setting.type) {
        case 'switch':
            return <Switch id={id} disabled={disabled} aria-label={setting.label} checked={value === 'true'} onChange={(on) => onChange(String(on))} />;
        case 'select':
            return <Select {...common} options={setting.options} value={value} onChange={(option) => onChange(String(option))} />;
        case 'number':
            return (
                <NumberInput
                    {...common}
                    min={setting.min ?? undefined}
                    max={setting.max ?? undefined}
                    format={{ useGrouping: false, maximumFractionDigits: 0 }}
                    value={value === '' ? null : Number(value)}
                    // The control rounds large numbers, which is no edit.
                    onValueChange={(number) => number !== Number(value) && onChange(number === null ? '' : String(number))}
                />
            );
        case 'motd':
            return <TextArea {...common} rows={2} value={value} onChange={(event) => onChange(event.target.value)} />;
        case 'secret':
            return <SecretField {...common} label={setting.label} value={value} onChange={onChange} />;
        default:
            return <Input {...common} value={value} onChange={(event) => onChange(event.target.value)} />;
    }
}
