import SmsConfirmationModal from '@/components/SmsConfirmationModal';
import SmsRejectionModal from '@/components/SmsRejectionModal';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@/components/ui/collapsible';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head } from '@inertiajs/react';
import { ChevronDownIcon, ChevronUpIcon, Printer } from 'lucide-react';
import { useState } from 'react';

// Interfaces
interface DocumentType {
    id: number;
    code: string;
    title: string;
}

interface UserInfo {
    id: number;
    name: string;
    type: string;
}

interface Priority {
    id: number;
    user_role: string;
    user_info: UserInfo;
    ordering: number;
    is_success: number;
    created_at: string;
    updated_at: string;
}

interface DocumentProduct {
    id: number;
    title: string;
    measure: string;
    quantity: number;
    amount: number;
    nomenclature: string;
    product_code: string | null;
    warehouse_code: string | null;
    warehouse_name: string | null;
    note: string;
}

interface HistoryItem {
    id: number;
    user_info: UserInfo;
    is_success: number;
    created_at: string;
    return_info?: Array<{ id: number; note: string }>;
}

interface Document {
    id: number;
    number: string;
    type: number;
    main_tool: string;
    date_order: string;
    total_amount: number;
    is_draft: boolean;
    is_returned: boolean;
    is_finished: boolean;
    status: number;
    products: DocumentProduct[];
    priority?: Priority[];
    document_type: DocumentType;
    user_info: UserInfo;
    note?: string | null;
    notes?: ReturnNote[];
    created_at: string;
    updated_at: string;
}

interface ReturnNote {
    id: number;
    note: string;
    is_solved: number | boolean;
    created_at: string;
    from_info?: { id: number; name: string; type: string } | null;
}

interface StaffList {
    director?: {
        name: string;
    };
}

interface ShowDocumentProps {
    document: Document;
    mainToolName?: string | null;
    history?: HistoryItem[];
    staff?: StaffList;
    user: UserInfo;
}

const workerTypeLabels: Record<string, string> = {
    admin: 'Администратор',
    frp: 'МОЛ',
    header_frp: 'Старший МОЛ',
    dep_head: 'Начальник отдела',
    deputy_director: 'Заместитель директора',
    director: 'Директор',
    buxgalter: 'Бухгалтер',
    assigned: 'Назначенный сотрудник',
};

export default function ShowDocument({ document, mainToolName = null, history = [], staff, user }: ShowDocumentProps) {
    const [historyExpanded, setHistoryExpanded] = useState(false);
    const [showSmsModal, setShowSmsModal] = useState(false);
    const [showRejectModal, setShowRejectModal] = useState(false);

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'АКТ', href: '/documents' },
        { title: `АКТ №${document.number}`, href: '#' },
    ];

    const formatDate = (dateString: string) => {
        return new Date(dateString).toLocaleString('ru-RU', {
            day: '2-digit',
            month: '2-digit',
            year: 'numeric',
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
        });
    };

    const getWorkerType = (type: string) => {
        return workerTypeLabels[type] || type;
    };

    const checkOrder = () => {
        const priority = document.priority?.find((el) => el?.ordering === document.status);
        if (!priority) return false;

        // assigned (tayinlangan xodim) uchun - user_id tekshirish
        if (priority.user_role === 'assigned') {
            const userPriority = document.priority?.find(
                (el) => el?.ordering === document.status && el?.user_role === 'assigned' && el?.user_info?.id === user?.id,
            );
            return userPriority && userPriority.is_success === 0;
        }

        // header_frp — Приём-передача (direct) da boshliq bosqichi user_id bilan belgilanadi:
        // faqat o'sha bevosita boshliq (senior) tasdiqlay oladi.
        // Ketma-ket workflow'da user_id bo'lmaydi — rol bo'yicha tekshiriladi (quyida).
        if (priority.user_role === 'header_frp' && priority.user_info?.id) {
            return priority.user_info.id === user?.id && priority.is_success === 0;
        }

        // Boshqa rollar (director, buxgalter, header_frp, frp) uchun
        // user_role mos kelishi VA is_success = 0 bo'lishi kerak
        return priority.user_role === user?.type && priority.is_success === 0;
    };

    const handleConfirm = (type: 'confirm' | 'cancel') => {
        if (type === 'cancel') {
            setShowRejectModal(true);
        } else {
            setShowSmsModal(true);
        }
    };

    const handleSmsSuccess = () => {
        window.location.reload();
    };

    const getDocumentTypeTitle = () => {
        return `Акт ${document.document_type.title} №${document.number} от ${new Date(document.date_order).toLocaleDateString('ru-RU')}`;
    };

    const getResponsiblePerson = () => {
        // header_frp / deputy_director yaratgan aktda frp bosqichi yo'q — muallif ko'rsatiladi (issue #29, #30)
        return document.priority?.find((el) => el.user_role === 'frp')?.user_info?.name || document.user_info?.name || '';
    };

    const documentTypeId = Number(document.type);
    const lastReturnNote = document.notes && document.notes.length > 0 ? document.notes[document.notes.length - 1] : null;

    // Приём-передача (to'g'ridan-to'g'ri workflow) — priority zanjirida 'assigned' bosqichi bor
    const isTransferDocument = Boolean(document.priority?.some((el) => el.user_role === 'assigned'));
    const senderPerson = document.priority?.find((el) => Number(el.ordering) === 1)?.user_info?.name || document.user_info?.name || '';
    const receiverPerson = document.priority?.find((el) => el.user_role === 'assigned')?.user_info?.name || '';
    const showTransferOsRow = isTransferDocument && Boolean(document.main_tool);
    // «Склад» ustuni faqat qatorlarda sklad saqlangan hujjatlarda ko'rsatiladi (eski hujjatlar buzilmaydi)
    const hasWarehouseColumn = document.products.some((p) => !!p.warehouse_name);
    // «Код» ustuni (issue #44) — tovar ETC kodi saqlangan hujjatlarda
    const hasCodeColumn = document.products.some((p) => !!p.product_code);

    const getDocumentDescription = () => {
        const responsiblePerson = getResponsiblePerson();
        const typeCode = document.document_type?.code;

        if (isTransferDocument) {
            return (
                <>
                    Мы нижеподписавшиеся составили настоящий акт о том, что нижеуказанные материальные ценности были переданы от{' '}
                    <span className="font-semibold">{senderPerson}</span> Материально ответственному лицу{' '}
                    <span className="font-semibold">{receiverPerson}</span>
                </>
            );
        }

        if (documentTypeId === 1 || typeCode === 'mounted') {
            return (
                <>
                    Мы нижеподписавшиеся составили настоящий акт о том, что нижеуказанные материалы были установлены{' '}
                    <span className="font-semibold">{document.main_tool}</span>. Материально ответственное лицо{' '}
                    <span className="font-semibold">{responsiblePerson}</span>
                </>
            );
        }

        if (documentTypeId === 2 || typeCode === 'dismantling') {
            // Issue #19: sklad nomi qo'shtirnoq ichida, matn shabloni so'zma-so'z
            return (
                <>
                    Мы нижеподписавшиеся составили настоящий акт о том, что нижеуказанные материалы были демонтированы с &quot;
                    <span className="font-semibold break-words">{document.main_tool}</span>&quot; на баланс Материально ответственного лица{' '}
                    <span className="font-semibold">{responsiblePerson}</span>
                </>
            );
        }

        if (documentTypeId === 3 || typeCode === 'write_offs') {
            return (
                <>
                    Мы нижеподписавшиеся составили настоящий акт о том, что нижеуказанные материалы действительно пришли в непригодное состояние и их
                    дальнейшее использование нецелесообразно. Подлежат к списанию с Материально ответственного лица{' '}
                    <span className="font-semibold">{responsiblePerson}</span>
                </>
            );
        }

        if (typeCode === 'modernization') {
            return (
                <>
                    Мы нижеподписавшиеся составили настоящий акт о том, что нижеуказанные материалы были заменены в рамках модернизации оборудования.
                    Старые материалы подлежат возврату на склад, новые материалы переданы под ответственность Материально ответственного лица{' '}
                    <span className="font-semibold">{responsiblePerson}</span>
                </>
            );
        }

        return (
            <>
                Мы нижеподписавшиеся составили настоящий акт о том, что нижеуказанные материалы были обработаны. Материально ответственное лицо{' '}
                <span className="font-semibold">{responsiblePerson}</span>
            </>
        );
    };

    const handlePrint = () => {
        window.print();
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`АКТ №${document.number}`} />
            <div className="flex h-full flex-1 flex-col gap-4 overflow-x-auto rounded-xl p-4">
                {/* Print Button */}
                <div className="mx-auto flex w-full max-w-4xl justify-end print:hidden">
                    {!!document.is_finished && (
                        <Button onClick={handlePrint} variant="default" className="gap-2">
                            <Printer className="h-4 w-4" />
                            Сохранить
                        </Button>
                    )}
                </div>

                {/* Document View Container */}
                {/* Rad etish sababi — qaytarilgan aktda muallifga aniq ko'rinishi kerak (issue #32) */}
                {!!document.is_returned && lastReturnNote && (
                    <div className="mx-auto w-full max-w-4xl rounded-lg border border-red-300 bg-red-50 p-4 text-sm dark:border-red-800 dark:bg-red-950/40 print:hidden">
                        <div className="mb-1 font-semibold text-red-800 dark:text-red-200">Документ возвращён (Отказ)</div>
                        <div className="text-red-900 dark:text-red-100">
                            <span className="font-medium">
                                {lastReturnNote.from_info?.name ?? '—'}
                                {lastReturnNote.from_info?.type
                                    ? ` (${workerTypeLabels[lastReturnNote.from_info.type] ?? lastReturnNote.from_info.type})`
                                    : ''}
                            </span>
                            {' · '}
                            {formatDate(lastReturnNote.created_at)}
                        </div>
                        <div className="mt-2 whitespace-pre-line text-red-900 dark:text-red-100">
                            <span className="font-medium">Причина: </span>
                            {lastReturnNote.note}
                        </div>
                    </div>
                )}

                <Card className="print-area mx-auto w-full max-w-4xl">
                    <CardContent className="p-8" style={{ fontFamily: 'Times New Roman, Times, serif' }}>
                        {/* Header with Approval Section */}
                        <div className="mb-8 flex justify-end">
                            <div className="text-center">
                                <div className="font-bold">Утверждаю</div>
                                <div>Заместитель Генерального директора</div>
                                <div>ООО «Ist Telekom»</div>
                                <div className="mt-2">{staff?.director?.name || ''}</div>
                            </div>
                        </div>

                        {/* Document Title and Description */}
                        <div className="mb-8 text-center">
                            <div className="mb-4 text-lg font-semibold">{getDocumentTypeTitle()}</div>
                            <div className="text-justify">{getDocumentDescription()}</div>
                        </div>

                        {/* Products Table */}
                        <div className="mb-8">
                            <table className="w-full border-collapse border dark:border-white">
                                <thead>
                                    <tr>
                                        <th className="border p-2 text-center dark:border-white">№</th>
                                        {hasCodeColumn && <th className="border p-2 text-center dark:border-white">Код</th>}
                                        <th className="border p-2 text-center dark:border-white">Наименование</th>
                                        {hasWarehouseColumn && <th className="border p-2 text-center dark:border-white">Склад</th>}
                                        <th className="border p-2 text-center dark:border-white">Ед.изм.</th>
                                        <th className="border p-2 text-center dark:border-white">Кол-во</th>
                                        {documentTypeId === 3 && <th className="border p-2 text-center dark:border-white">Причина списания</th>}
                                        {isTransferDocument && <th className="border p-2 text-center dark:border-white">Комментарий</th>}
                                    </tr>
                                </thead>
                                <tbody>
                                    {showTransferOsRow && (
                                        <tr>
                                            <td className="border p-2 text-center dark:border-white">1</td>
                                            {hasCodeColumn && <td className="border p-2 text-center dark:border-white"></td>}
                                            <td className="border p-2 text-center font-semibold dark:border-white">
                                                {mainToolName || document.main_tool}
                                            </td>
                                            {hasWarehouseColumn && <td className="border p-2 text-center dark:border-white"></td>}
                                            <td className="border p-2 text-center dark:border-white"></td>
                                            <td className="border p-2 text-center dark:border-white">1</td>
                                            {isTransferDocument && <td className="border p-2 text-center dark:border-white"></td>}
                                        </tr>
                                    )}
                                    {document.products.map((product, index) => (
                                        <tr key={`product-${index}`}>
                                            <td className="border p-2 text-center dark:border-white">{index + (showTransferOsRow ? 2 : 1)}</td>
                                            {hasCodeColumn && (
                                                <td className="border p-2 text-center whitespace-nowrap dark:border-white">
                                                    {product.product_code ?? ''}
                                                </td>
                                            )}
                                            <td className="border p-2 text-center dark:border-white">{product.title}</td>
                                            {hasWarehouseColumn && (
                                                <td className="border p-2 text-center dark:border-white">{product.warehouse_name ?? ''}</td>
                                            )}
                                            <td className="border p-2 text-center dark:border-white">{product.measure}.</td>
                                            <td className="border p-2 text-center dark:border-white">{product.quantity}</td>
                                            {documentTypeId === 3 && <td className="border p-2 text-center dark:border-white">{product.note}</td>}
                                            {isTransferDocument && <td className="border p-2 text-center dark:border-white">{product.note}</td>}
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>

                        {/* Qo'shimcha ma'lumot (Дополнительная информация) — Списания uchun ixtiyoriy izoh */}
                        {document.note && document.note.trim() !== '' && (
                            <div className="mb-8 text-justify">
                                <span className="font-semibold">Дополнительная информация: </span>
                                {document.note}
                            </div>
                        )}

                        {/* History Section */}
                        <div className="mb-8 print:hidden">
                            <Collapsible open={historyExpanded} onOpenChange={setHistoryExpanded}>
                                <CollapsibleTrigger className="flex w-full items-center gap-2 rounded-lg p-4">
                                    <span className="font-medium">История документа</span>
                                    {historyExpanded ? <ChevronUpIcon className="h-4 w-4" /> : <ChevronDownIcon className="h-4 w-4" />}
                                </CollapsibleTrigger>
                                <CollapsibleContent>
                                    <Card className="mt-2">
                                        <CardContent className="p-4">
                                            <div className="space-y-4">
                                                {history.map((item, index) => (
                                                    <div
                                                        key={`history-${item.id}-${index}`}
                                                        className="flex items-start gap-4 border-b pb-4 last:border-b-0"
                                                    >
                                                        <div
                                                            className={`flex h-6 w-6 items-center justify-center rounded-full text-sm dark:text-white ${
                                                                index === 0 ? 'bg-blue-500' : item.is_success === 1 ? 'bg-green-500' : 'bg-red-500'
                                                            }`}
                                                        >
                                                            {index === 0 ? '+' : item.is_success === 1 ? '✓' : '✗'}
                                                        </div>
                                                        <div className="flex-1">
                                                            <div className="mb-1 text-sm text-gray-500">
                                                                {index === 0 ? formatDate(document.created_at) : item.created_at}
                                                            </div>
                                                            <div className="mb-1 font-medium">
                                                                {getWorkerType(item.user_info.type)} — {item.user_info.name}
                                                            </div>
                                                            <div className="text-sm">
                                                                Положение дел:{' '}
                                                                {index === 0 ? 'СОЗДАННЫЙ' : item.is_success === 1 ? 'ПОДТВЕРЖДЕН' : 'Отменено'}
                                                            </div>
                                                            {item.is_success === 0 && item.return_info && (
                                                                <div className="mt-2 text-sm text-red-600">
                                                                    {item.return_info.map((info) => (
                                                                        <p key={info.id}>- {info.note}</p>
                                                                    ))}
                                                                </div>
                                                            )}
                                                        </div>
                                                    </div>
                                                ))}
                                            </div>
                                        </CardContent>
                                    </Card>
                                </CollapsibleContent>
                            </Collapsible>
                        </div>

                        {/* Signature Blocks */}
                        <div className="mb-8 flex justify-between">
                            {/* ОТПРАВЛЕНО Block */}
                            {document.priority && document.priority.length > 0 && (
                                <div>
                                    {document.priority.map(
                                        (priority, index) =>
                                            index === 0 &&
                                            priority.is_success === 1 && (
                                                <div
                                                    key={`sent-${index}`}
                                                    className="rounded-lg border-4 border-gray-400 p-4"
                                                    style={{ width: '300px' }}
                                                >
                                                    <div>{formatDate(priority.updated_at)}</div>
                                                    <div className="my-2 text-center font-bold">ОТПРАВЛЕНО</div>
                                                    <div>{priority.user_info?.name}</div>
                                                </div>
                                            ),
                                    )}
                                </div>
                            )}

                            {/* ПОДТВЕРЖДЕН Block */}
                            {document.priority && document.priority.length > 0 && (
                                <div>
                                    {document.priority.map(
                                        (priority, index) =>
                                            index > 0 &&
                                            priority.is_success === 1 && (
                                                <div
                                                    key={`confirmed-${index}`}
                                                    className="rounded-lg border-4 border-teal-500 p-4"
                                                    style={{ width: '300px' }}
                                                >
                                                    <div>{formatDate(priority.updated_at)}</div>
                                                    <div className="my-2 text-center font-bold">ПОДТВЕРЖДЕН</div>
                                                    <div>{priority.user_info.name}</div>
                                                    <div className="text-sm text-gray-600 dark:text-gray-300">
                                                        {getWorkerType(priority.user_role)}
                                                    </div>
                                                </div>
                                            ),
                                    )}
                                </div>
                            )}
                        </div>
                    </CardContent>
                </Card>

                {/* Action Buttons */}
                {!document.is_finished && checkOrder() && (
                    <div className="mx-auto flex max-w-4xl gap-4 print:hidden">
                        <Button onClick={() => handleConfirm('confirm')} className="min-w-[200px]" size="lg">
                            Подтвердить
                        </Button>
                        <Button onClick={() => handleConfirm('cancel')} variant="destructive" className="min-w-[200px]" size="lg">
                            Отказать
                        </Button>
                    </div>
                )}
            </div>

            {/* SMS Confirmation Modal */}
            <SmsConfirmationModal
                isOpen={showSmsModal}
                onClose={() => setShowSmsModal(false)}
                documentId={document.id}
                onSuccess={handleSmsSuccess}
            />

            {/* SMS Rejection Modal */}
            <SmsRejectionModal
                isOpen={showRejectModal}
                onClose={() => setShowRejectModal(false)}
                documentId={document.id}
                onSuccess={handleSmsSuccess}
            />
        </AppLayout>
    );
}
