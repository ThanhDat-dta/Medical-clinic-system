<?php
declare(strict_types=1);

namespace App\Controller\Api\Doctor;

use App\Controller\AppController;
use App\Controller\Api\ArticleImageUploadTrait;
use Cake\Event\EventInterface;
use Cake\I18n\FrozenTime;
use Cake\Utility\Text;

class ArticlesController extends AppController
{
    use ArticleImageUploadTrait;

    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);
        $this->requireRole(['doctor']);
    }

    public function index()
    {
        $doctor = $this->currentDoctor();
        $articles = $this->fetchTable('Articles')->find()
            ->where(['doctor_id' => $doctor->id, 'author_type' => 'doctor'])
            ->order(['created_at' => 'DESC'])
            ->all()
            ->toArray();

        return $this->respond(['articles' => $articles]);
    }

    public function uploadImage()
    {
        return $this->processImageUpload('article-images');
    }

    public function add()
    {
        $doctor = $this->currentDoctor();
        $data = $this->validatedArticleData($this->request->getData());
        if (isset($data['error'])) {
            return $this->respondError($data['error'], 422);
        }

        $table = $this->fetchTable('Articles');
        $entity = $table->newEntity([
            ...$data,
            'slug' => $this->uniqueSlug((string)$data['title']),
            'author_type' => 'doctor',
            'doctor_id' => $doctor->id,
            'admin_author_name' => null,
            'status' => 'pending',
            'is_published' => false,
            'published_at' => null,
        ]);
        if (!$table->save($entity)) {
            return $this->respondError('Không thể gửi bài viết.', 422, ['errors' => $entity->getErrors()]);
        }

        return $this->respond(['article' => $entity], 201);
    }

    public function edit($id)
    {
        $doctor = $this->currentDoctor();
        $table = $this->fetchTable('Articles');
        $article = $table->find()->where([
            'id' => $id,
            'doctor_id' => $doctor->id,
            'author_type' => 'doctor',
        ])->firstOrFail();
        $data = $this->validatedArticleData($this->request->getData());
        if (isset($data['error'])) {
            return $this->respondError($data['error'], 422);
        }

        if (isset($data['title']) && $data['title'] !== $article->title) {
            $data['slug'] = $this->uniqueSlug((string)$data['title'], (int)$id);
        }
        $table->patchEntity($article, $data);
        $article->status = 'pending';
        $article->is_published = false;
        $article->published_at = null;
        $table->saveOrFail($article);

        return $this->respond(['article' => $article]);
    }

    public function delete($id)
    {
        $doctor = $this->currentDoctor();
        $table = $this->fetchTable('Articles');
        $article = $table->find()->where([
            'id' => $id,
            'doctor_id' => $doctor->id,
            'author_type' => 'doctor',
            'status !=' => 'published',
        ])->firstOrFail();
        $table->deleteOrFail($article);

        return $this->respond(['message' => 'Đã xóa bản gửi duyệt.']);
    }

    private function currentDoctor()
    {
        return $this->fetchTable('Doctors')->find()
            ->where(['user_id' => $this->currentUserId()])
            ->firstOrFail();
    }

    private function validatedArticleData(array $data): array
    {
        $title = trim((string)($data['title'] ?? ''));
        $category = trim((string)($data['category'] ?? ''));
        if ($title === '' || mb_strlen($title) > 255 || $category === '') {
            return ['error' => 'Vui lòng nhập tiêu đề (tối đa 255 ký tự) và chọn chuyên đề.'];
        }

        $cover = $data['cover_image_url'] ?? null;
        if ($cover !== null && $cover !== '' && (!$this->isHttpUrl((string)$cover))) {
            return ['error' => 'Ảnh bìa không hợp lệ.'];
        }
        $images = $data['content_images'] ?? [];
        if (!is_array($images) || count($images) > 12) {
            return ['error' => 'Danh sách ảnh minh họa không hợp lệ hoặc vượt quá 12 ảnh.'];
        }
        foreach ($images as $image) {
            if (!is_string($image) || !$this->isHttpUrl($image)) {
                return ['error' => 'Có đường dẫn ảnh minh họa không hợp lệ.'];
            }
        }

        return [
            'title' => $title,
            'category' => $category,
            'excerpt' => $data['excerpt'] ?? null,
            'content' => $data['content'] ?? null,
            'cover_image_url' => $cover ?: null,
            'content_images' => array_values(array_unique($images)),
            'read_minutes' => max(1, min(120, (int)($data['read_minutes'] ?? 4))),
            'is_featured' => false,
        ];
    }

    private function isHttpUrl(string $url): bool
    {
        return filter_var($url, FILTER_VALIDATE_URL)
            && in_array(strtolower((string)parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true);
    }

    private function uniqueSlug(string $title, ?int $ignoreId = null): string
    {
        $base = Text::slug(mb_strtolower($title));
        $slug = $base;
        $table = $this->fetchTable('Articles');
        $suffix = 1;
        do {
            $query = $table->find()->where(['slug' => $slug]);
            if ($ignoreId !== null) {
                $query->where(['id !=' => $ignoreId]);
            }
            if ($query->count() === 0) {
                return $slug;
            }
            $slug = $base . '-' . (++$suffix);
        } while (true);
    }
}
