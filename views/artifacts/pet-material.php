<?php /* Immutable, self-contained owner-download HTML. No public URL or tracker. */ ?>
<!doctype html>
<html lang="zh-CN" data-weui-theme="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>寻宠网页素材</title>
<?php foreach ($artifactCssUris as $cssUri): ?>
<link rel="stylesheet" href="<?php echo View::assetUri($cssUri); ?>">
<?php endforeach; ?>
</head>
<body><main class="weui-article">
<h1>寻找<?php echo View::e($species); ?> · <?php echo View::e($petName); ?></h1>
<p>走失时间：<?php echo View::e($lostTime); ?></p>
<p>走失地点：<?php echo View::e(trim($lostArea . ' ' . $lostLocation)); ?></p>
<?php foreach ($photos as $photo): ?>
<p><img src="<?php echo View::assetUri($photo); ?>" alt="<?php echo View::e($petName); ?>辨认照片"></p>
<?php endforeach; ?>
<section><h2>辨认信息</h2>
<?php foreach (['品种'=>$petType, '性别'=>$petSex, '体型'=>$petSize, '毛色'=>$furColor] as $label=>$value): if ($value !== ''): ?>
<p><?php echo View::e($label); ?>：<?php echo View::e($value); ?></p>
<?php endif; endforeach; ?>
<p><?php echo nl2br(View::e($description)); ?></p>
</section>
<section><h2>看到请联系<?php echo View::e($contactName); ?></h2>
<?php if ($contactPhone !== ''): ?><p><a href="tel:<?php echo View::e($contactPhone); ?>"><?php echo View::e($contactPhone); ?></a></p><?php endif; ?>
</section>
<p class="weui-footer__text">本物料由用户自行分发，不承诺找回结果。请勿追赶或惊吓宠物。</p>
</main></body></html>
