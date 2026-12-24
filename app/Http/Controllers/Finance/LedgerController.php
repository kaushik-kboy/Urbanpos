<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Concerns\HasSorting;
use App\Http\Controllers\Controller;
use App\Models\Ledger;
use Illuminate\Http\Request;

class LedgerController extends Controller
{
    use HasSorting;

    private const GROUPS = [
        'Sundry Debtors', 'Sundry Creditors', 'Cash in Hand', 'Bank Account',
        'Sales Account', 'Purchase Account', 'Duties & Taxes', 'Indirect Income',
        'Indirect Expense', 'Capital Account', 'Fixed Assets', 'Current Liabilities',
    ];

    public function index(Request $request)
    {
        $query = Ledger::query();

        $activeBranch = session('active_branch_id');
        if ($activeBranch && $activeBranch !== 'all' && is_numeric($activeBranch)) {
            $query->where('branch_id', (int) $activeBranch);
        }

        if ($request->filled('search')) {
            $query->where('name', 'like', "%{$request->search}%");
        }

        if ($request->filled('ledger_group')) {
            $query->where('ledger_group', $request->ledger_group);
        }

        if ($request->filled('status')) {
            $query->where('status', (bool)$request->status);
        }

        $allowedSorts = [
            'name' => 'name',
            'ledger_group' => 'ledger_group',
            'code' => 'code',
            'opening_balance' => 'opening_balance',
            'status' => 'status',
            'id' => 'id',
        ];
        $this->applySorting($query, $allowedSorts, [
            'ledger_group' => 'asc',
            'name' => 'asc',
        ]);

        $ledgers = $query->paginate(30)->withQueryString();
        $ledgers->getCollection()->transform(function (Ledger $ledger) {
            $ledger->current_balance = $ledger->balance();

            return $ledger;
        });

        $groups = self::GROUPS;

        return view('finance.ledgers.index', compact('ledgers', 'groups'));
    }

    public function create()
    {
        $groups = array_combine(self::GROUPS, self::GROUPS);

        return view('finance.ledgers.create', compact('groups'));
    }

    public function store(Request $request)
    {
        $data = $this->validateData($request);
        if (empty($data['branch_id'])) {
            $activeBranch = session('active_branch_id');
            $data['branch_id'] = ($activeBranch && $activeBranch !== 'all' && is_numeric($activeBranch))
                ? (int) $activeBranch
                : ($request->user()?->branch_id ?? 1);
        }
        Ledger::create($data);

        return redirect()->route('finance.ledgers.index')->with('status', 'Ledger created successfully.');
    }

    public function edit(Ledger $ledger)
    {
        $groups = array_combine(self::GROUPS, self::GROUPS);

        return view('finance.ledgers.edit', compact('ledger', 'groups'));
    }

    public function update(Request $request, Ledger $ledger)
    {
        $data = $this->validateData($request);
        $ledger->update($data);

        return redirect()->route('finance.ledgers.index')->with('status', 'Ledger updated successfully.');
    }

    public function destroy(Ledger $ledger)
    {
        if ($ledger->customer_id || $ledger->supplier_id) {
            return redirect()->route('finance.ledgers.index')->with('status', 'Cannot delete a ledger linked to a Customer/Supplier — delete the master record instead.');
        }

        if ($ledger->lines()->exists()) {
            return redirect()->route('finance.ledgers.index')->with('status', 'Cannot delete a ledger with existing journal entries — it has posting history.');
        }

        $ledger->delete();

        return redirect()->route('finance.ledgers.index')->with('status', 'Ledger deleted.');
    }

    private function validateData(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'ledger_group' => ['required', 'in:'.implode(',', self::GROUPS)],
            'opening_balance' => ['required', 'numeric', 'min:0'],
            'opening_balance_type' => ['required', 'in:Debit,Credit'],
            'status' => ['required', 'boolean'],
        ]);
    }
}
