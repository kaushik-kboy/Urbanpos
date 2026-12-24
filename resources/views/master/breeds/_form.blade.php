<x-field name="name" label="Car Model Name" :value="$breed->name ?? ''" />
<x-select name="pet_type_id" label="Car Make" :options="$petTypes" :selected="$breed->pet_type_id ?? ''" placeholder="Select a car make" />
<x-bool-select name="status" label="Status" :value="$breed->status ?? true" />
