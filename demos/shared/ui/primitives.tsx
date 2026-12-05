import type { ButtonHTMLAttributes, ReactNode, ComponentPropsWithoutRef } from 'react';
import * as Dialog from '@radix-ui/react-dialog';
import * as Tooltip from '@radix-ui/react-tooltip';
import {useLocale} from './locale';

export function Button({className='',...props}:ButtonHTMLAttributes<HTMLButtonElement>) {
  return <button type="button" {...props} className={'ek-button '+className}/>;
}
export function TextInput({className='',...props}:ComponentPropsWithoutRef<'input'>) {
  return <input {...props} className={'ek-input '+className}/>;
}
export function Status({children,kind='neutral'}:{children:ReactNode;kind?:'neutral'|'success'|'warning'|'error'}) {
  return <span className={'ek-status ek-status-'+kind}>{children}</span>;
}
export function Notice({children,error=false}:{children:ReactNode;error?:boolean}) {
  return <div className={'ek-notice'+(error?' ek-notice-error':'')} role={error?'alert':'status'}>{children}</div>;
}
export function Tip({label,children}:{label:string;children:ReactNode}) {
  return <Tooltip.Provider delayDuration={250}><Tooltip.Root><Tooltip.Trigger asChild>{children}</Tooltip.Trigger><Tooltip.Portal><Tooltip.Content className="ek-tip" sideOffset={6}>{label}</Tooltip.Content></Tooltip.Portal></Tooltip.Root></Tooltip.Provider>;
}
export function Panel({open,onOpenChange,trigger,title,description,children}:{open:boolean;onOpenChange:(v:boolean)=>void;trigger:ReactNode;title:string;description:string;children:ReactNode}) {
  const {t}=useLocale();
  return <Dialog.Root open={open} onOpenChange={onOpenChange}>
    <Dialog.Trigger asChild>{trigger}</Dialog.Trigger>
    <Dialog.Portal><Dialog.Overlay className="ek-overlay"/><Dialog.Content className="ek-panel">
      <div className="ek-panel-top"><div><Dialog.Title className="ek-panel-title">{title}</Dialog.Title><Dialog.Description className="ek-panel-desc">{description}</Dialog.Description></div>
      <Dialog.Close asChild><Button aria-label={t('close')} className="ek-close">×</Button></Dialog.Close></div>
      {children}
    </Dialog.Content></Dialog.Portal>
  </Dialog.Root>;
}
