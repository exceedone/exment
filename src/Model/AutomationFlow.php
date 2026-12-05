<?php

namespace Exceedone\Exment\Model;

use Exceedone\Exment\Services\Automation\FlowDefinition;
use Illuminate\Database\Eloquent\Model;

/**
 * An automation (ISS00165): a flow of FlowDefinition, kept as JSON. It runs as the person who made
 * it (created_user_id), checked at each run (FlowRunner).
 *
 * @property int $id
 * @property string $name
 * @property bool $enabled
 * @property string $definition
 * @property int|null $created_user_id
 * @property int|null $updated_user_id
 * @property \Carbon\Carbon|null $created_at
 * @property \Carbon\Carbon|null $updated_at
 */
class AutomationFlow extends Model
{
    protected $table = 'automation_flows';

    protected $guarded = ['id'];

    protected $casts = [
        'id' => 'integer',
        'enabled' => 'boolean',
        'created_user_id' => 'integer',
        'updated_user_id' => 'integer',
    ];

    /**
     * The flow as an array (empty when the stored JSON cannot be read).
     *
     * @return array<string, mixed>
     */
    public function flow(): array
    {
        $flow = json_decode(strval($this->definition), true);
        return is_array($flow) ? $flow : [];
    }

    /**
     * Keep a flow: only a valid one (FlowDefinition::errors() empty). Returns the codes of what is
     * wrong (nothing saved then).
     *
     * @param array<string, mixed> $flow
     * @return array<int, string>
     */
    public function setFlow(array $flow): array
    {
        $errors = FlowDefinition::errors($flow);
        if (count($errors) > 0) {
            return $errors;
        }
        $this->name = strval($flow['name']);
        $this->definition = strval(json_encode($flow, JSON_UNESCAPED_UNICODE));
        return [];
    }

    /** The key of the flow for RunLimits ("flow:<id>"). */
    public function key(): string
    {
        return 'flow:' . $this->id;
    }
}
