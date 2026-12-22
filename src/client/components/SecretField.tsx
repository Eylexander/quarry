import { Button, Input, NamedIcon, type InputProps } from '@pterodactyl/sdk';
import { useState } from 'react';
import { useText } from '../text';

type Props = Omit<InputProps, 'type' | 'onChange' | 'onValueChange'> & { label: string; onChange: (value: string) => void };

/** The panel has its own since 2.0.0-beta.3, but on an older one importing it breaks the page. */
export default function SecretField({ label, onChange, ...input }: Props) {
    const t = useText();
    const [visible, setVisible] = useState(false);
    const toggle = t(visible ? 'form.hide' : 'form.show', { title: label });

    return (
        <div className='qy:flex qy:items-center qy:gap-2'>
            <Input {...input} type={visible ? 'text' : 'password'} autoComplete='off' onChange={(event) => onChange(event.target.value)} />
            <Button.Text size='small' className='qy:shrink-0' aria-label={toggle} title={toggle} onClick={() => setVisible(!visible)}>
                <NamedIcon name={visible ? 'eye-off' : 'eye'} aria-hidden />
            </Button.Text>
        </div>
    );
}
