<?php
declare(strict_types=1);

namespace App\Controller\Api\Admin;

use App\Controller\AppController;
use Cake\Event\EventInterface;
use Cake\I18n\FrozenTime;

class ChatKnowledgeController extends AppController
{
    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);
        $this->requireRole(['admin']);
    }

    public function index()
    {
        $entries = $this->fetchTable('ChatKnowledge')->find()
            ->order(['category' => 'ASC', 'title' => 'ASC'])
            ->all()
            ->toArray();

        return $this->respond(['entries' => $entries]);
    }

    public function add()
    {
        $table = $this->fetchTable('ChatKnowledge');
        try {
            $data = $this->validatedData();
        } catch (\InvalidArgumentException $exception) {
            return $this->respondError($exception->getMessage(), 422);
        }
        $entry = $table->newEntity($data);
        if (!$table->save($entry)) {
            return $this->respondError('Không thể lưu kiến thức chatbot.', 422, ['errors' => $entry->getErrors()]);
        }

        return $this->respond(['entry' => $entry], 201);
    }

    public function edit($id)
    {
        $table = $this->fetchTable('ChatKnowledge');
        $entry = $table->get($id);
        try {
            $data = $this->validatedData();
        } catch (\InvalidArgumentException $exception) {
            return $this->respondError($exception->getMessage(), 422);
        }
        $entry = $table->patchEntity($entry, $data);
        $entry->updated_at = FrozenTime::now();
        if (!$table->save($entry)) {
            return $this->respondError('Không thể cập nhật kiến thức chatbot.', 422, ['errors' => $entry->getErrors()]);
        }

        return $this->respond(['entry' => $entry]);
    }

    public function delete($id)
    {
        $table = $this->fetchTable('ChatKnowledge');
        $entry = $table->get($id);
        $table->deleteOrFail($entry);

        return $this->respond(['message' => 'Đã xóa mục kiến thức chatbot.']);
    }

    private function validatedData(): array
    {
        $input = $this->request->getData();
        $allowed = ['title', 'category', 'content', 'is_active'];
        $data = array_intersect_key($input, array_flip($allowed));

        foreach (['title', 'category', 'content'] as $field) {
            if (array_key_exists($field, $data)) {
                if ($field === 'category' && $data[$field] === null) {
                    continue;
                }
                if (!is_string($data[$field])) {
                    throw new \InvalidArgumentException('Tiêu đề, danh mục và nội dung phải là văn bản.');
                }
                $data[$field] = trim($data[$field]);
            }
        }
        if (array_key_exists('is_active', $data) && !is_bool($data['is_active'])) {
            throw new \InvalidArgumentException('Trạng thái bật/tắt mục kiến thức không hợp lệ.');
        }

        return $data;
    }
}
