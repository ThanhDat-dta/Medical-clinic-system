<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\AppController;

/**
 * Tin tức & Kiến thức sức khỏe - đọc công khai (không cần đăng nhập).
 * Phần bác sĩ/admin tạo & quản lý bài viết sẽ làm ở lượt sau; hiện tại đây
 * chỉ là API đọc, dữ liệu bài viết đã có sẵn qua seed (schema_v4_articles.sql).
 */
class ArticlesController extends AppController
{
    protected array $publicActions = ["index", "view"];

    public function index()
    {
        $category = $this->request->getQuery('category');
        $sort = $this->request->getQuery('sort', 'latest'); // latest|popular
        $search = $this->request->getQuery('search');

        $query = $this->fetchTable('Articles')->find()
            ->where(['is_published' => true])
            ->contain(['Doctors.DoctorProfiles']);

        if ($category) {
            $query->where(['category' => $category]);
        }
        if ($search) {
            $query->where(['title LIKE' => '%' . $search . '%']);
        }

        $query->order($sort === 'popular' ? ['view_count' => 'DESC'] : ['published_at' => 'DESC']);

        $articles = $query->all()->toArray();
        $featured = $this->fetchTable('Articles')->find()
            ->where(['is_published' => true, 'is_featured' => true])
            ->contain(['Doctors.DoctorProfiles'])
            ->order(['published_at' => 'DESC'])
            ->first();

        $categories = $this->fetchTable('Articles')->find()
            ->select(['category'])
            ->where(['is_published' => true])
            ->distinct(['category'])
            ->all()
            ->extract('category')
            ->toArray();

        return $this->respond([
            'articles' => $articles,
            'featured' => $featured,
            'categories' => array_values($categories),
        ]);
    }

    public function view($idOrSlug)
    {
        $table = $this->fetchTable('Articles');
        $conditions = is_numeric($idOrSlug)
            ? ['OR' => ['id' => (int)$idOrSlug, 'slug' => $idOrSlug]]
            : ['slug' => $idOrSlug];

        $article = $table->find()
            ->where(['is_published' => true])
            ->where($conditions)
            ->contain(['Doctors.DoctorProfiles'])
            ->firstOrFail();

        $article->view_count += 1;
        $table->save($article);

        return $this->respond(['article' => $article]);
    }
}