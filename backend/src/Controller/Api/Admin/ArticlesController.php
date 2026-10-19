<?php
declare(strict_types=1);

namespace App\Controller\Api\Admin;

use App\Controller\AppController;
use App\Controller\Api\ArticleImageUploadTrait;
use Cake\Event\EventInterface;
use Cake\I18n\FrozenTime;
use Cake\Utility\Text;

/** "Đăng bài / Tin tức" - admin quản lý toàn bộ bài viết (mọi trạng thái) */
class ArticlesController extends AppController
{
    use ArticleImageUploadTrait;

    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);
        $this->requireRole($this->request->getParam('action') === 'uploadImage' ? ['admin', 'doctor'] : ['admin']);
    }

    public function index()
    {
        $status = $this->request->getQuery('status'); // draft|pending|published
        $category = $this->request->getQuery('category');
        $search = $this->request->getQuery('search');

        $query = $this->fetchTable('Articles')->find()
            ->contain(['Doctors.DoctorProfiles'])
            ->order(['Articles.created_at' => 'DESC']);

        if ($status) {
            $query->where(['status' => $status]);
        }
        if ($category) {
            $query->where(['category' => $category]);
        }
        if ($search) {
            $query->where(['title LIKE' => "%{$search}%"]);
        }

        return $this->respond(['articles' => $query->all()->toArray()]);
    }

    public function add()
    {
        $data = $this->request->getData();
        $table = $this->fetchTable('Articles');
        try {
            $coverImageUrl = $this->normalizeImageUrl($data['cover_image_url'] ?? null);
            $contentImages = $this->normalizeImageUrls($data['content_images'] ?? []);
        } catch (\InvalidArgumentException $e) {
            return $this->respondError($e->getMessage(), 422);
        }

        $entity = $table->newEntity([
            'title' => $data['title'],
            'slug' => $this->uniqueSlug($data['title']),
            'excerpt' => $data['excerpt'] ?? null,
            'content' => $data['content'] ?? null,
            'cover_image_url' => $coverImageUrl,
            'content_images' => $contentImages,
            'category' => $data['category'],
            'author_type' => 'admin',
            'admin_author_name' => $data['admin_author_name'] ?? 'Đội ngũ Phòng Khám Master',
            'read_minutes' => $data['read_minutes'] ?? 4,
            'is_featured' => $data['is_featured'] ?? false,
            'status' => 'published',
            'is_published' => true,
            'published_at' => FrozenTime::now(),
        ]);

        if (!$table->save($entity)) {
            return $this->respondError('Không thể lưu bài viết.', 422, ['errors' => $entity->getErrors()]);
        }

        return $this->respond(['article' => $entity], 201);
    }

    public function edit($id)
    {
        $table = $this->fetchTable('Articles');
        $entity = $table->get($id);
        $data = $this->request->getData();
        try {
            if (array_key_exists('cover_image_url', $data)) {
                $data['cover_image_url'] = $this->normalizeImageUrl($data['cover_image_url']);
            }
            if (array_key_exists('content_images', $data)) {
                $data['content_images'] = $this->normalizeImageUrls($data['content_images']);
            }
        } catch (\InvalidArgumentException $e) {
            return $this->respondError($e->getMessage(), 422);
        }

        if (!empty($data['title']) && $data['title'] !== $entity->title) {
            $data['slug'] = $this->uniqueSlug($data['title'], $id);
        }
        if (($data['status'] ?? $entity->status) === 'published' && !$entity->published_at) {
            $data['published_at'] = FrozenTime::now();
        }
        $entity = $table->patchEntity($entity, $data);
        $table->saveOrFail($entity);

        return $this->respond(['article' => $entity]);
    }

    public function delete($id)
    {
        $table = $this->fetchTable('Articles');
        $table->delete($table->get($id));

        return $this->respond(['message' => 'Đã xóa bài viết.']);
    }

    public function approve($id)
    {
        $table = $this->fetchTable('Articles');
        $article = $table->get($id);
        if ($article->author_type !== 'doctor' || $article->status !== 'pending') {
            return $this->respondError('Chỉ có thể duyệt bài đang chờ của bác sĩ.', 422);
        }
        $article->status = 'published';
        $article->is_published = true;
        $article->published_at = FrozenTime::now();
        $table->saveOrFail($article);

        return $this->respond(['article' => $article]);
    }

    public function returnToDraft($id)
    {
        $table = $this->fetchTable('Articles');
        $article = $table->get($id);
        if ($article->author_type !== 'doctor' || $article->status !== 'pending') {
            return $this->respondError('Chỉ có thể trả bài đang chờ duyệt về bản nháp.', 422);
        }
        $article->status = 'draft';
        $article->is_published = false;
        $article->published_at = null;
        $table->saveOrFail($article);

        return $this->respond(['article' => $article]);
    }

    public function uploadImage()
    {
        return $this->processImageUpload('article-images');
    }

    private function uniqueSlug(string $title, ?int $ignoreId = null): string
    {
        $base = Text::slug(mb_strtolower($title));
        $slug = $base;
        $table = $this->fetchTable('Articles');
        $i = 1;
        while (true) {
            $query = $table->find()->where(['slug' => $slug]);
            if ($ignoreId) {
                $query->where(['id !=' => $ignoreId]);
            }
            if ($query->count() === 0) {
                return $slug;
            }
            $slug = $base . '-' . (++$i);
        }
    }

    private function normalizeImageUrl(mixed $url): ?string
    {
        if ($url === null || trim((string)$url) === '') {
            return null;
        }

        $url = trim((string)$url);
        if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(strtolower((string)parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)) {
            throw new \InvalidArgumentException('Đường dẫn ảnh phải là URL http hoặc https hợp lệ.');
        }

        return $url;
    }

    private function normalizeImageUrls(mixed $urls): array
    {
        if (!is_array($urls)) {
            throw new \InvalidArgumentException('Danh sách ảnh minh họa không hợp lệ.');
        }

        $urls = array_values(array_unique(array_filter(array_map(
            fn(mixed $url): ?string => $this->normalizeImageUrl($url),
            $urls
        ))));
        if (count($urls) > 12) {
            throw new \InvalidArgumentException('Mỗi bài viết chỉ được có tối đa 12 ảnh minh họa.');
        }

        return $urls;
    }
}