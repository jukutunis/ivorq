import AppLayout from '@/Layouts/AppLayout';
import { Head, Link, useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';

interface Vendor {
    id: string;
    name: string;
}

interface InventoryItem {
    id: string;
    name: string;
    sku: string | null;
}

interface InventoryUnit {
    id: string;
    name: string;
    code: string;
}

interface PurchaseOrderLine {
    id: string;
    purchase_order_id: string;
    inventory_item_id: string;
    ordered_quantity: number;
    received_quantity: number;
    remaining_quantity: number;
    inventory_item: InventoryItem | null;
    unit: InventoryUnit | null;
    unit_id: string | null;
}

interface PurchaseOrder {
    id: string;
    property_id: string;
    po_no: string;
    vendor_id: string;
    vendor: Vendor | null;
    status: string;
    lines: PurchaseOrderLine[];
    created_at: string;
}

interface StockMovement {
    id: string;
    quantity: number;
    movement_type: string | { value: string };
    occurred_at: string;
}

interface ReceiptLine {
    id: string;
    received_quantity: number;
    inventory_item: InventoryItem | null;
    inventory_location_id: string;
    stock_movement: StockMovement | null;
    stock_movement_id: string | null;
}

interface GoodsReceipt {
    id: string;
    receipt_number: string;
    status: string;
    received_at: string | null;
    purchase_order: PurchaseOrder | null;
    lines: ReceiptLine[];
    received_by_user: { name: string } | null;
    created_at: string;
}

interface ReceivingLocation {
    id: string;
    name: string;
    type: string;
}

interface Props {
    approvedPos: PurchaseOrder[];
    recentReceipts: GoodsReceipt[];
    confirmationExists: boolean;
    canReceive: boolean;
    receivingLocations: ReceivingLocation[];
    handoffRequested: boolean;
    focusedPurchaseOrderId: string | null;
}

export default function GoodsReceiptWorkspace({ approvedPos, recentReceipts, confirmationExists, canReceive, receivingLocations, handoffRequested, focusedPurchaseOrderId }: Props) {
    const [selectedPO, setSelectedPO] = useState<PurchaseOrder | null>(null);
    const [showCreateForm, setShowCreateForm] = useState(false);

    const form = useForm({
        purchase_order_id: '',
        lines: [] as {
            purchase_order_line_id: string;
            inventory_location_id: string;
            inventory_unit_id: string;
            received_quantity: number;
        }[],
    });

    const selectPO = (po: PurchaseOrder) => {
        if (!canReceive) return;
        setSelectedPO(po);
        form.clearErrors();
        form.setData({
            purchase_order_id: po.id,
            lines: po.lines.filter(l => Number(l.remaining_quantity) > 0 && l.unit?.id === l.unit_id && l.inventory_item).map(l => ({
            purchase_order_line_id: l.id,
            inventory_location_id: '',
            inventory_unit_id: l.unit_id || '',
            received_quantity: 0,
            })),
        });
        setShowCreateForm(true);
    };

    const updateLine = (index: number, changes: Partial<(typeof form.data.lines)[number]>) => {
        form.setData('lines', form.data.lines.map((line, i) => i === index ? { ...line, ...changes } : line));
    };

    const selectedLines = form.data.lines.filter(line => line.received_quantity > 0);
    const validSelection = selectedLines.length > 0 && selectedLines.every(line => {
        const source = selectedPO?.lines.find(l => l.id === line.purchase_order_line_id);
        return source && line.received_quantity >= 0.001 &&
            line.received_quantity <= Number(source.remaining_quantity.toFixed(3)) &&
            receivingLocations.some(location => location.id === line.inventory_location_id);
    });

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        if (!canReceive || !validSelection) return;
        form.transform(data => ({ ...data, lines: data.lines.filter(line => line.received_quantity > 0) }));
        form.post('/operations/inventory/goods-receipts', {
            onSuccess: () => {
                setShowCreateForm(false);
                setSelectedPO(null);
            },
        });
    };

    const receivingPos = approvedPos.filter(po =>
        po.status === 'APPROVED' || po.status === 'ISSUED' || po.status === 'PARTIALLY_RECEIVED'
    );

    const focusedPO = receivingPos.find(po => po.id === focusedPurchaseOrderId);
    useEffect(() => {
        if (focusedPO) {
            document.getElementById('receiving-po-' + focusedPO.id)?.scrollIntoView({ block: 'nearest' });
        }
    }, [focusedPO?.id]);

    return (
        <AppLayout>
            <Head title="Goods Receipt" />

            <div className="flex items-center justify-between mb-6">
                <div>
                    <h1 className="text-2xl font-bold text-gray-900">Goods Receipt</h1>
                    <p className="text-sm text-gray-500 mt-1">
                        Controlled receipt posting through Inventory Ledger
                    </p>
                </div>
            </div>

            {handoffRequested && <div role="status" className="mb-4 rounded-lg border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-800">
                {focusedPO ? <>Selected purchase order: <strong>{focusedPO.po_no || focusedPO.id.slice(-8)}</strong>. No receipt has been created.</> : 'Requested purchase order is unavailable in the current controlled receiving list.'}
            </div>}
            {!canReceive && <p role="status" className="mb-4 rounded-lg border border-gray-200 bg-gray-50 px-4 py-3 text-sm text-gray-600">Read-only access. Creating or posting receipts requires receiving permission.</p>}

            {/* Sensitive Confirmation Status */}
            {canReceive && <div className={`px-4 py-3 rounded-lg mb-6 text-sm ${confirmationExists ? 'bg-green-50 text-green-700 border border-green-200' : 'bg-amber-50 text-amber-700 border border-amber-200'}`}>
                {confirmationExists
                    ? 'Sensitive confirmation active. You may post receipts.'
                    : (
                        <span>
                            Sensitive confirmation required before posting.{' '}
                            <Link href="/system/sensitive-action-confirmation" className="underline font-medium">
                                Confirm now
                            </Link>
                        </span>
                    )}
            </div>}

            {/* Approved POs Ready to Receive */}
            <div className="bg-white rounded-lg shadow overflow-hidden mb-8">
                <div className="px-6 py-4 border-b border-gray-100">
                    <h2 className="text-sm font-semibold text-gray-700">
                        Approved Purchase Orders Ready to Receive
                    </h2>
                </div>
                {receivingPos.length === 0 ? (
                    <div className="px-6 py-10 text-center text-gray-400 text-sm">
                        No approved purchase orders waiting for receipt.
                    </div>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead className="bg-gray-50 border-b border-gray-200">
                                <tr>
                                    <th className="text-left px-6 py-3 text-xs font-medium text-gray-500 uppercase tracking-wider">PO</th>
                                    <th className="text-left px-6 py-3 text-xs font-medium text-gray-500 uppercase tracking-wider">Vendor</th>
                                    <th className="text-left px-6 py-3 text-xs font-medium text-gray-500 uppercase tracking-wider">Status</th>
                                    <th className="text-right px-6 py-3 text-xs font-medium text-gray-500 uppercase tracking-wider">Lines</th>
                                    <th className="text-center px-6 py-3 text-xs font-medium text-gray-500 uppercase tracking-wider">Action</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-100">
                                {receivingPos.map(po => (
                                    <tr key={po.id} id={'receiving-po-' + po.id} data-handoff-selected={focusedPO?.id === po.id ? 'true' : undefined} className={focusedPO?.id === po.id ? 'bg-blue-50' : 'hover:bg-gray-50'}>
                                        <td className="px-6 py-3 font-medium text-gray-900">{po.po_no || po.id.slice(-8)}{focusedPO?.id === po.id && <span className="mt-1 block text-xs text-blue-700">Handoff selected</span>}</td>
                                        <td className="px-6 py-3 text-gray-600">{po.vendor?.name ?? '—'}</td>
                                        <td className="px-6 py-3">
                                            <span className="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-blue-100 text-blue-700">
                                                {po.status}
                                            </span>
                                        </td>
                                        <td className="px-6 py-3 text-right text-gray-600">{po.lines.length}</td>
                                        <td className="px-6 py-3 text-center">
                                            {canReceive ? <button
                                                onClick={() => selectPO(po)}
                                                className="text-xs bg-blue-600 text-white px-3 py-1 rounded hover:bg-blue-700"
                                            >
                                                Receive
                                            </button> : <span className="text-xs text-gray-500">Read only</span>}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>

            {/* Create Receipt Form */}
            {canReceive && showCreateForm && selectedPO && (
                <div className="bg-white rounded-lg shadow overflow-hidden mb-8 border-2 border-blue-200">
                    <div className="px-6 py-4 border-b border-gray-100 flex items-center justify-between">
                        <h2 className="text-sm font-semibold text-gray-700">
                            Create Goods Receipt — PO {selectedPO.po_no || selectedPO.id.slice(-8)}
                        </h2>
                        <button onClick={() => setShowCreateForm(false)} className="text-gray-400 hover:text-gray-600">
                            Cancel
                        </button>
                    </div>
                    <form onSubmit={handleSubmit} className="p-6">
                        <p className="mb-4 text-sm text-gray-600">Enter quantities only for items received now. Leave other lines at zero to omit them from this draft.</p>
                        {receivingLocations.length === 0 && <p role="status" className="mb-4 text-sm text-amber-700">No receiving locations are available in this property.</p>}
                        {selectedPO.lines.filter(l => !form.data.lines.some(line => line.purchase_order_line_id === l.id)).map(line => (
                            <div key={line.id} className="mb-3 rounded border p-3 text-sm text-gray-600">
                                {line.inventory_item?.name ?? 'Unavailable item'} — {Number(line.remaining_quantity) <= 0 ? 'Fully received' : 'Inventory item or order unit unavailable'}
                            </div>
                        ))}
                        {Object.values(form.errors).length > 0 && <div role="alert" className="mb-4 rounded border border-red-200 p-3 text-sm text-red-700">{Object.values(form.errors).map((error, i) => <p key={i}>{error}</p>)}</div>}
                        <div className="space-y-4">
                            {form.data.lines.map((line, idx) => {
                                const poLine = selectedPO.lines.find(l => l.id === line.purchase_order_line_id)!;
                                return (
                                    <div key={poLine.id} className="border border-gray-200 rounded-lg p-4">
                                        <div className="flex items-center justify-between mb-2">
                                            <span className="font-medium text-sm text-gray-700">
                                                {poLine.inventory_item?.name ?? poLine.inventory_item_id}
                                            </span>
                                            <span className="text-xs text-gray-500">
                                                Remaining: {Number(poLine.remaining_quantity).toFixed(3)}
                                            </span>
                                        </div>
                                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                                            <div>
                                                <label htmlFor={'location-' + poLine.id} className="block text-xs text-gray-500 mb-1">Receiving location</label>
                                                <select id={'location-' + poLine.id}
                                                    value={line.inventory_location_id}
                                                    onChange={e => updateLine(idx, { inventory_location_id: e.target.value })}
                                                    className="w-full border border-gray-300 rounded px-3 py-1.5 text-sm"
                                                    required={line.received_quantity > 0}
                                                >
                                                    <option value="">Select location</option>
                                                    {receivingLocations.map(location => <option key={location.id} value={location.id}>{location.name}{location.type ? ' — ' + location.type : ''}</option>)}
                                                </select>
                                            </div>
                                            <div>
                                                <span className="block text-xs text-gray-500 mb-1">Order unit</span>
                                                <div className="rounded bg-gray-50 px-3 py-1.5 text-sm">{poLine.unit?.name} ({poLine.unit?.code})</div>
                                            </div>
                                            <div>
                                                <label htmlFor={'quantity-' + poLine.id} className="block text-xs text-gray-500 mb-1">Qty Received</label>
                                                <input
                                                    id={'quantity-' + poLine.id}
                                                    type="number"
                                                    step="0.001"
                                                    min="0"
                                                    max={Number(poLine.remaining_quantity.toFixed(3))}
                                                    value={line.received_quantity || ''}
                                                    onChange={e => updateLine(idx, { received_quantity: parseFloat(e.target.value) || 0 })}
                                                    className="w-full border border-gray-300 rounded px-3 py-1.5 text-sm"
                                                />
                                            </div>
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                        <div className="mt-6 flex justify-end">
                            <button
                                type="submit"
                                disabled={form.processing || !validSelection}
                                className="bg-blue-600 text-white px-6 py-2 rounded text-sm hover:bg-blue-700 disabled:opacity-50"
                            >
                                {form.processing ? 'Creating...' : 'Create Draft Receipt'}
                            </button>
                        </div>
                    </form>
                </div>
            )}

            {/* Recent Posted Receipts */}
            <div className="bg-white rounded-lg shadow overflow-hidden">
                <div className="px-6 py-4 border-b border-gray-100">
                    <h2 className="text-sm font-semibold text-gray-700">Recent Posted Goods Receipts</h2>
                </div>
                {recentReceipts.length === 0 ? (
                    <div className="px-6 py-10 text-center text-gray-400 text-sm">
                        No goods receipts posted yet.
                    </div>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead className="bg-gray-50 border-b border-gray-200">
                                <tr>
                                    <th className="text-left px-6 py-3 text-xs font-medium text-gray-500 uppercase tracking-wider">GRN #</th>
                                    <th className="text-left px-6 py-3 text-xs font-medium text-gray-500 uppercase tracking-wider">PO</th>
                                    <th className="text-left px-6 py-3 text-xs font-medium text-gray-500 uppercase tracking-wider">Vendor</th>
                                    <th className="text-left px-6 py-3 text-xs font-medium text-gray-500 uppercase tracking-wider">Status</th>
                                    <th className="text-left px-6 py-3 text-xs font-medium text-gray-500 uppercase tracking-wider">Received At</th>
                                    <th className="text-left px-6 py-3 text-xs font-medium text-gray-500 uppercase tracking-wider">Receiver</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-100">
                                {recentReceipts.map(gr => (
                                    <tr key={gr.id} className="hover:bg-gray-50">
                                        <td className="px-6 py-3 font-medium text-gray-900">
                                            <Link href={`/operations/inventory/goods-receipts/${gr.id}`} className="hover:text-blue-600">
                                                {gr.receipt_number}
                                            </Link>
                                        </td>
                                        <td className="px-6 py-3 text-gray-600">{gr.purchase_order?.id?.slice(-8) ?? '—'}</td>
                                        <td className="px-6 py-3 text-gray-600">{gr.purchase_order?.vendor?.name ?? '—'}</td>
                                        <td className="px-6 py-3">
                                            <span className={`inline-flex items-center px-2 py-0.5 rounded text-xs font-medium ${
                                                gr.status === 'POSTED' ? 'bg-green-100 text-green-700' : 'bg-gray-100 text-gray-700'
                                            }`}>
                                                {gr.status}
                                            </span>
                                        </td>
                                        <td className="px-6 py-3 text-gray-500 text-xs">
                                            {gr.received_at ? new Date(gr.received_at).toLocaleDateString() : '—'}
                                        </td>
                                        <td className="px-6 py-3 text-gray-600">{gr.received_by_user?.name ?? '—'}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
