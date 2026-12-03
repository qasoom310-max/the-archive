<?php

declare(strict_types=1);

namespace Modules\Limousine\Models;

use App\Erp\Contracts\DefinesIrModel;
use App\Erp\Registry\FieldDefinition;
use App\Erp\Registry\ModelDefinition;
use App\Erp\Registry\ViewDefinition;
use Illuminate\Database\Eloquent\Model;

/**
 * Someone who brings us a job or a customer and is paid a commission for it.
 * Each trip records who brought it and how much ({@see LimoLeg::$agent_commission});
 * this is only the list of names, so one person's trips add up in one place.
 *
 * @property int $id
 * @property string $name
 * @property string|null $phone
 * @property string|null $notes
 * @property bool $active
 */
final class LimoAgent extends Model implements DefinesIrModel
{
    protected $table = 'limo_agents';

    /** @var list<string> */
    protected $fillable = ['name', 'phone', 'notes', 'active'];

    /** @var array<string, mixed> */
    protected $attributes = ['active' => true];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    public static function irModelDefinition(): ModelDefinition
    {
        return new ModelDefinition(
            model: 'limousine.agent',
            name: 'Commission agent',
            class: self::class,
            table: 'limo_agents',
            module: 'limousine',
            fields: [
                new FieldDefinition('name', 'Name', 'char', required: true, sequence: 10),
                new FieldDefinition('phone', 'Phone', 'char', sequence: 20),
                new FieldDefinition('notes', 'Notes', 'text', sequence: 30),
                new FieldDefinition('active', 'Active', 'boolean', sequence: 40),
            ],
            views: [
                new ViewDefinition('Commission agents', 'list', [
                    'columns' => [
                        ['field' => 'name', 'label' => 'Name', 'sortable' => true],
                        ['field' => 'phone', 'label' => 'Phone'],
                        ['field' => 'active', 'label' => 'Active', 'format' => 'toggle'],
                    ],
                    'default_sort' => [['field' => 'name', 'dir' => 'asc']],
                    'per_page' => 20,
                    'searchable' => ['name', 'phone'],
                    'open' => '/app/limousine/agent/{id}',
                ]),
                new ViewDefinition('Commission agent', 'form', [
                    'cols' => 2,
                    'fields' => [
                        ['field' => 'name', 'label' => 'Name', 'widget' => 'text', 'required' => true],
                        ['field' => 'phone', 'label' => 'Phone', 'widget' => 'text'],
                        ['field' => 'notes', 'label' => 'Notes', 'widget' => 'textarea', 'help' => 'How they bring us work, or how they like to be paid.'],
                        ['field' => 'active', 'label' => 'Active', 'widget' => 'checkbox', 'help' => 'Untick to stop offering this person on new trips. Their past trips stay.'],
                    ],
                ]),
            ],
        );
    }
}
