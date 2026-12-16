@props([
    'agenda',
    'storeRoute' => 'agenda.note.store',
    'updateRoute' => 'agenda.note.update',
    'destroyRoute' => 'agenda.note.destroy',
])

@php
    $noteList = $agenda->notes
        ->sortByDesc('created_at')
        ->values()
        ->map(
            fn ($n) => [
                'id' => $n->id,
                'topic' => $n->topic,
                'decision' => $n->decision,
                'remarks' => $n->remarks,
                'pj' => $n->pj,
            ],
        )
        ->values();
    $createUrl = route($storeRoute, $agenda);
    $updateTemplate = route($updateRoute, [$agenda, '__ID__']);
    $initialForm = [
        'topic' => old('topic', ''),
        'decision' => old('decision', ''),
        'remarks' => old('remarks', ''),
        'pj' => old('pj', ''),
    ];
@endphp

{{-- Satu tabel notulensi (bentuk sama dengan export laporan agenda) --}}
<section id="note-form-section" x-data="noteEditor()"
    class="bg-white rounded-3xl border border-slate-200/80 shadow-sm overflow-hidden scroll-mt-5">
    <div class="px-5 md:px-6 pt-5 pb-4 border-b border-slate-100 flex items-center justify-between gap-3.5">
        <div class="min-w-0">
            <h2 class="text-sm md:text-base font-extrabold text-slate-900">Notulensi Rapat</h2>
            <p class="text-[11px] md:text-xs text-slate-400 font-medium mt-0.5">{{ $agenda->notes->count() }} catatan pembahasan</p>
        </div>
        <button type="button" @click="startCreate()"
            class="inline-flex items-center gap-1.5 px-4 py-2.5 rounded-xl bg-primary text-white text-[11px] md:text-xs font-bold shadow-md shadow-primary/20 hover:bg-primary-700 transition-all">
            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15"/></svg>
            Tambah Notulensi
        </button>
    </div>

    <div class="px-5 md:px-6 py-6 overflow-x-auto">
        <table class="w-full min-w-[680px] text-left border-collapse">
            <thead>
                <tr class="bg-primary-700 text-white">
                    <th class="px-4 py-3.5 text-left text-[10px] font-semibold uppercase tracking-wider w-12">No</th>
                    <th class="px-4 py-3.5 text-left text-[10px] font-semibold uppercase tracking-wider">Topik</th>
                    <th class="px-4 py-3.5 text-left text-[10px] font-semibold uppercase tracking-wider">Pembahasan</th>
                    <th class="px-4 py-3.5 text-left text-[10px] font-semibold uppercase tracking-wider">Kesimpulan</th>
                    <th class="px-4 py-3.5 text-left text-[10px] font-semibold uppercase tracking-wider">PJ</th>
                    <th class="px-4 py-3.5 text-left text-[10px] font-semibold uppercase tracking-wider">Waktu</th>
                    <th class="px-4 py-3.5 text-right text-[10px] font-semibold uppercase tracking-wider">Aksi</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @foreach($agenda->notes->sortByDesc('created_at')->values() as $index => $note)
                    <tr x-show="editingId !== {{ $note->id }}">
                        <td class="px-4 py-3.5 text-sm text-slate-400 font-medium">{{ $index + 1 }}</td>
                        <td class="px-4 py-3.5 text-sm font-semibold text-slate-900 break-words min-w-[140px]">{{ $note->topic }}</td>
                        <td class="px-4 py-3.5 text-sm text-slate-600 break-words min-w-[160px]">{{ $note->decision }}</td>
                        <td class="px-4 py-3.5 text-sm text-slate-600 break-words min-w-[140px]">{{ $note->remarks ?? '—' }}</td>
                        <td class="px-4 py-3.5 text-sm text-slate-700 font-semibold break-words min-w-[120px]">{{ $note->pj ?? '—' }}</td>
                        <td class="px-4 py-3.5 text-sm text-slate-500 whitespace-nowrap">{{ $note->created_at->format('H:i') }}</td>
                        <td class="px-4 py-3.5 text-right">
                            <div class="flex items-center justify-end gap-2">
                                <button type="button" @click="startEdit({{ $note->id }})"
                                    class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg text-[10px] md:text-[11px] font-bold text-slate-400 hover:text-primary hover:bg-primary/5 transition cursor-pointer"
                                    title="Edit catatan ini">
                                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
                                    <span>Edit</span>
                                </button>
                                <form method="POST" action="{{ route($destroyRoute, [$agenda, $note]) }}" class="inline" onsubmit="return confirm('Hapus notulensi ini?')">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit"
                                        class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg text-[10px] md:text-[11px] font-bold text-slate-400 hover:text-red-500 hover:bg-red-50 transition cursor-pointer"
                                        title="Hapus catatan ini">
                                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                                        <span>Hapus</span>
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>

                    <tr x-show="editingId === {{ $note->id }}">
                        <td class="px-4 py-3.5 text-sm text-slate-400 font-medium">{{ $index + 1 }}</td>
                        <td class="px-4 py-3.5">
                            <input type="text" name="topic" form="note-form-{{ $note->id }}" value="{{ old('topic', $note->topic) }}" required
                                class="block w-full px-3 py-2 rounded-xl border border-slate-200 bg-slate-50/60 text-sm font-semibold text-slate-800">
                            @error('topic') <p class="text-rose-500 text-[11px] md:text-xs font-semibold mt-1.5">{{ $message }}</p> @enderror
                        </td>
                        <td class="px-4 py-3.5">
                            <textarea name="decision" form="note-form-{{ $note->id }}" rows="2" required
                                class="block w-full px-3 py-2 rounded-xl border border-slate-200 bg-slate-50/60 text-sm text-slate-600 resize-y">{{ old('decision', $note->decision) }}</textarea>
                            @error('decision') <p class="text-rose-500 text-[11px] md:text-xs font-semibold mt-1.5">{{ $message }}</p> @enderror
                        </td>
                        <td class="px-4 py-3.5">
                            <textarea name="remarks" form="note-form-{{ $note->id }}" rows="2"
                                class="block w-full px-3 py-2 rounded-xl border border-slate-200 bg-slate-50/60 text-sm text-slate-600 resize-y">{{ old('remarks', $note->remarks) }}</textarea>
                            @error('remarks') <p class="text-rose-500 text-[11px] md:text-xs font-semibold mt-1.5">{{ $message }}</p> @enderror
                        </td>
                        <td class="px-4 py-3.5">
                            <input type="text" name="pj" form="note-form-{{ $note->id }}" value="{{ old('pj', $note->pj) }}" required
                                class="block w-full px-3 py-2 rounded-xl border border-slate-200 bg-slate-50/60 text-sm text-slate-700">
                            @error('pj') <p class="text-rose-500 text-[11px] md:text-xs font-semibold mt-1.5">{{ $message }}</p> @enderror
                        </td>
                        <td class="px-4 py-3.5 text-sm text-slate-500 whitespace-nowrap">{{ $note->created_at->format('H:i') }}</td>
                        <td class="px-4 py-3.5 text-right">
                            <form method="POST" id="note-form-{{ $note->id }}" data-note-id="{{ $note->id }}" action="{{ route($updateRoute, [$agenda, $note]) }}">
                                @csrf
                                @method('PUT')
                                <div class="flex items-center justify-end gap-2">
                                    <button type="button" @click="saveEdit({{ $note->id }})"
                                        class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg bg-primary text-white text-[10px] md:text-[11px] font-bold shadow-md shadow-primary/20 hover:bg-primary-700 transition-all">
                                        Simpan
                                    </button>
                                    <button type="button" @click="cancelEdit()"
                                        class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg bg-gray-100 text-gray-600 text-[10px] md:text-[11px] font-bold hover:bg-gray-200 transition-colors">
                                        Batal
                                    </button>
                                </div>
                            </form>
                        </td>
                    </tr>
                @endforeach

                @if($agenda->notes->count() === 0)
                    <tr x-show="editingId !== 'new'">
                        <td colspan="7" class="px-4 py-12 text-center">
                            <p class="text-slate-500 font-bold text-xs md:text-sm">Belum ada catatan</p>
                            <p class="text-[11px] md:text-xs text-slate-400 font-medium mt-1">Jadilah yang pertama menambahkan notulensi rapat ini</p>
                        </td>
                    </tr>
                @endif

                <tr x-show="editingId === 'new'">
                    <td class="px-4 py-3.5 text-sm text-slate-400 font-medium">-</td>
                    <td class="px-4 py-3.5">
                        <input type="text" name="topic" x-model="form.topic" required placeholder="cth: Evaluasi pelayanan triwulan I"
                            class="block w-full px-3 py-2 rounded-xl border border-slate-200 bg-slate-50/60 text-sm font-semibold text-slate-800">
                        @error('topic') <p class="text-rose-500 text-[11px] md:text-xs font-semibold mt-1.5">{{ $message }}</p> @enderror
                    </td>
                    <td class="px-4 py-3.5">
                        <textarea name="decision" rows="2" x-model="form.decision" required placeholder="Tuliskan jalannya pembahasan..."
                            class="block w-full px-3 py-2 rounded-xl border border-slate-200 bg-slate-50/60 text-sm text-slate-600 resize-y"></textarea>
                        @error('decision') <p class="text-rose-500 text-[11px] md:text-xs font-semibold mt-1.5">{{ $message }}</p> @enderror
                    </td>
                    <td class="px-4 py-3.5">
                        <textarea name="remarks" rows="2" x-model="form.remarks" placeholder="Kesimpulan / tindak lanjut..."
                            class="block w-full px-3 py-2 rounded-xl border border-slate-200 bg-slate-50/60 text-sm text-slate-600 resize-y"></textarea>
                        @error('remarks') <p class="text-rose-500 text-[11px] md:text-xs font-semibold mt-1.5">{{ $message }}</p> @enderror
                    </td>
                    <td class="px-4 py-3.5">
                        <input type="text" name="pj" x-model="form.pj" required placeholder="Nama penanggung jawab"
                            class="block w-full px-3 py-2 rounded-xl border border-slate-200 bg-slate-50/60 text-sm text-slate-700">
                        @error('pj') <p class="text-rose-500 text-[11px] md:text-xs font-semibold mt-1.5">{{ $message }}</p> @enderror
                    </td>
                    <td class="px-4 py-3.5 text-sm text-slate-500">-</td>
                    <td class="px-4 py-3.5 text-right">
                        <form method="POST" action="{{ route($storeRoute, $agenda) }}">
                            @csrf
                            <button type="button" @click="saveCreate()"
                                class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg bg-primary text-white text-[10px] md:text-[11px] font-bold shadow-md shadow-primary/20 hover:bg-primary-700 transition-all">
                                Simpan
                            </button>
                            <button type="button" @click="cancelEdit()"
                                class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg bg-gray-100 text-gray-600 text-[10px] md:text-[11px] font-bold hover:bg-gray-200 transition-colors">
                                Batal
                            </button>
                        </form>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</section>

<script>
    window.NOTE_LIST = @json($noteList);
    window.CREATE_URL = @json($createUrl);
    window.UPDATE_TEMPLATE = @json($updateTemplate);

    function noteEditor() {
        return {
            editingId: null,
            action: window.CREATE_URL,
            method: 'POST',
            form: @json($initialForm),

            startEdit(noteId) {
                this.editingId = noteId;
                this.$nextTick(() => {
                    const el = document.getElementById('note-form-section');
                    if (el) el.scrollIntoView({ behavior: 'smooth', block: 'start' });
                });
            },

            startCreate() {
                this.editingId = 'new';
                this.action = window.CREATE_URL;
                this.method = 'POST';
                this.form = { topic: '', decision: '', remarks: '', pj: '' };
                this.$nextTick(() => {
                    const el = document.getElementById('note-form-section');
                    if (el) el.scrollIntoView({ behavior: 'smooth', block: 'start' });
                });
            },

            cancelEdit() {
                this.editingId = null;
                this.action = window.CREATE_URL;
                this.method = 'POST';
                this.form = { topic: '', decision: '', remarks: '', pj: '' };
            },

            saveCreate() {
                const data = new FormData();
                data.append('topic', this.form.topic);
                data.append('decision', this.form.decision);
                data.append('remarks', this.form.remarks);
                data.append('pj', this.form.pj);

                return fetch(window.CREATE_URL, {
                    method: 'POST',
                    body: data,
                    credentials: 'same-origin',
                    headers: {
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                }).then(async (response) => {
                    if (!response.ok) {
                        let detail = '';
                        try {
                            const json = await response.json();
                            detail = Object.values(json.errors || {}).flat().join('\n') || json.message || '';
                        } catch (e) {
                            try { detail = await response.text(); } catch (e2) {}
                        }
                        console.error('Create note failed', response.status, detail);
                        alert('Gagal menyimpan notulensi (' + response.status + '):\n' + (detail || 'Validasi gagal.'));
                        return;
                    }
                    window.location.reload();
                });
            },

            saveEdit(noteId) {
                const form = document.querySelector('form[data-note-id="' + noteId + '"]');
                if (!form) {
                    return;
                }

                const row = form.closest('tr');
                const data = new FormData(form);
                if (!data.has('_method')) {
                    data.append('_method', 'PUT');
                }
                if (!data.has('_token')) {
                    data.append('_token', document.querySelector('meta[name="csrf-token"]').getAttribute('content'));
                }

                // Input field berada di luar <form>, jadi ambil nilainya dari baris yang sedang diedit.
                if (row) {
                    const topic = row.querySelector('input[name="topic"]');
                    const decision = row.querySelector('textarea[name="decision"]');
                    const remarks = row.querySelector('textarea[name="remarks"]');
                    const pj = row.querySelector('input[name="pj"]');
                    if (topic) data.set('topic', topic.value);
                    if (decision) data.set('decision', decision.value);
                    if (remarks) data.set('remarks', remarks.value);
                    if (pj) data.set('pj', pj.value);
                }

                return fetch(form.action, {
                    method: 'POST',
                    body: data,
                    credentials: 'same-origin',
                    headers: {
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                }).then(async (response) => {
                    if (!response.ok) {
                        let detail = '';
                        try {
                            const json = await response.json();
                            detail = Object.values(json.errors || {}).flat().join('\n') || json.message || '';
                        } catch (e) {
                            try { detail = await response.text(); } catch (e2) {}
                        }
                        console.error('Update note failed', response.status, detail);
                        alert('Gagal menyimpan perubahan notulensi (' + response.status + '):\n' + (detail || 'Validasi gagal.'));
                        return;
                    }
                    window.location.reload();
                });
            },
        };
    }
</script>
