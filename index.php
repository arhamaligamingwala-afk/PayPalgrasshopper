<?php
// index.php
session_start();
header('X-Content-Type-Options: nosniff');

// ------------------------
// DB CONNECTION
// ------------------------
$DB_HOST = '127.0.0.1';
$DB_NAME = 'dbzvzuwkikwhz2';
$DB_USER = 'ui2l7qdzubiqm';
$DB_PASS = 'da0yqxeahvvr';

try {
    $pdo = new PDO("mysql:host=$DB_HOST;dbname=$DB_NAME;charset=utf8mb4", $DB_USER, $DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
    ]);
} catch (Exception $e) {
    // If DB connect fails, still show app but with DB-disabled message for saving progress
    $pdo = null;
    $dbError = $e->getMessage();
}

// ------------------------
// LESSONS (server-side statically defined JS lessons)
// This keeps lesson content in PHP so it's easy to modify.
// Each lesson includes: id, title, description, starterCode, tests (JS as string), hints, solution, points
// ------------------------
$LESSONS = [
    [
        'id' => 1,
        'title' => 'Say Hello',
        'description' => 'Return the string "Hello, World!" from the function `answer()`.',
        'starterCode' => "function answer(){\n    // your code here\n}\n\nconsole.log(answer());",
        'tests' => 'function runTests(runOutputCollector){
    try{
        if(typeof answer !== "function") return {ok:false, message:"`answer` must be a function."};
        var result = answer();
        if(result !== "Hello, World!") return {ok:false, message:"Expected \\\"Hello, World!\\\" but got: "+JSON.stringify(result)};
        return {ok:true, message:"Passed!"};
    }catch(e){return {ok:false, message:"Runtime error: "+e.message};}
}',
        'hints' => ['Define a function named `answer` that returns `"Hello, World!"`.', 'Use the return keyword.'],
        'solution' => "function answer(){\n    return \"Hello, World!\";\n}\n\nconsole.log(answer());",
        'points' => 10
    ],
    [
        'id' => 2,
        'title' => 'Sum Two Numbers',
        'description' => 'Create a function `sum(a, b)` that returns the sum of two numbers.',
        'starterCode' => "function sum(a, b){\n    // your code here\n}\n\nconsole.log(sum(2,3));",
        'tests' => 'function runTests(runOutputCollector){
    try{
        if(typeof sum !== "function") return {ok:false, message:"`sum` must be a function."};
        if(sum(2,3) !== 5) return {ok:false, message:"sum(2,3) should be 5."};
        if(sum(-1,1) !== 0) return {ok:false, message:"sum(-1,1) should be 0."};
        return {ok:true, message:"Passed!"};
    }catch(e){return {ok:false, message:"Runtime error: "+e.message};}
}',
        'hints' => ['Check how to add two values in JavaScript: `a + b`', 'Make sure to return the result.'],
        'solution' => "function sum(a, b){\n    return a + b;\n}\n\nconsole.log(sum(2,3));",
        'points' => 15
    ],
    // add more lessons here...
];

// ------------------------
// HELPERS
// ------------------------
function jsonResponse($data){
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit;
}

function requireDB(){
    global $pdo;
    if(!$pdo) jsonResponse(['ok'=>false,'error'=>'Database connection not available.']);
}

// ------------------------
// AJAX / API Endpoints
// action param controls behavior
// ------------------------
$action = $_REQUEST['action'] ?? '';

if($action === 'get_lessons'){
    // return lessons
    $public = array_map(function($l){ return [
        'id'=>$l['id'],
        'title'=>$l['title'],
        'description'=>$l['description'],
        'starterCode'=>$l['starterCode'],
        'hints'=>$l['hints'],
        'points'=>$l['points']
    ]; }, $LESSONS);
    jsonResponse(['ok'=>true,'lessons'=>$public]);
}

if($action === 'get_lesson'){
    $id = intval($_GET['id'] ?? 0);
    foreach($LESSONS as $l) if($l['id'] === $id) jsonResponse(['ok'=>true,'lesson'=>$l]);
    jsonResponse(['ok'=>false,'error'=>'Lesson not found']);
}

if($action === 'signup' && $_SERVER['REQUEST_METHOD'] === 'POST'){
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    if(!$email || !$password) jsonResponse(['ok'=>false,'error'=>'Email and password required']);
    if(!filter_var($email, FILTER_VALIDATE_EMAIL)) jsonResponse(['ok'=>false,'error'=>'Invalid email']);

    if(!$pdo) jsonResponse(['ok'=>false,'error'=>'Database not available.']);

    // ensure unique email
    $stmt = $pdo->prepare("SELECT id FROM users WHERE email = ?");
    $stmt->execute([$email]);
    if($stmt->fetch()) jsonResponse(['ok'=>false,'error'=>'Email already registered']);

    $pwHash = password_hash($password, PASSWORD_DEFAULT);
    $stmt = $pdo->prepare("INSERT INTO users (email, password_hash, created_at) VALUES (?, ?, NOW())");
    $stmt->execute([$email, $pwHash]);
    $uid = $pdo->lastInsertId();
    $_SESSION['user_id'] = $uid;
    jsonResponse(['ok'=>true,'user'=>['id'=>$uid,'email'=>$email]]);
}

if($action === 'login' && $_SERVER['REQUEST_METHOD'] === 'POST'){
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    if(!$email || !$password) jsonResponse(['ok'=>false,'error'=>'Email and password required']);
    if(!$pdo) jsonResponse(['ok'=>false,'error'=>'Database not available.']);

    $stmt = $pdo->prepare("SELECT id, password_hash FROM users WHERE email = ?");
    $stmt->execute([$email]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if(!$row || !password_verify($password, $row['password_hash'])) jsonResponse(['ok'=>false,'error'=>'Invalid credentials']);
    $_SESSION['user_id'] = $row['id'];
    jsonResponse(['ok'=>true,'user'=>['id'=>$row['id'],'email'=>$email]]);
}

if($action === 'logout'){
    session_destroy();
    jsonResponse(['ok'=>true]);
}

if($action === 'save_progress' && $_SERVER['REQUEST_METHOD'] === 'POST'){
    // payload: lessonId, score (points awarded), solved (1/0)
    if(!$pdo) jsonResponse(['ok'=>false,'error'=>'Database not available.']);
    if(!isset($_SESSION['user_id'])) jsonResponse(['ok'=>false,'error'=>'Not authenticated']);
    $uid = $_SESSION['user_id'];
    $lessonId = intval($_POST['lessonId'] ?? 0);
    $score = intval($_POST['score'] ?? 0);
    $solved = $_POST['solved'] ? 1 : 0;

    // upsert into user_progress (assumed table)
    // We will attempt: if a row exists, update; else insert. No DDL created here.
    $stmt = $pdo->prepare("SELECT id, solved, score FROM user_progress WHERE user_id = ? AND lesson_id = ?");
    $stmt->execute([$uid, $lessonId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if($row){
        // if already solved, keep max score and solved status
        $newSolved = $row['solved'] || $solved;
        $newScore = max(intval($row['score']), $score);
        $stmt = $pdo->prepare("UPDATE user_progress SET solved = ?, score = ?, updated_at = NOW() WHERE id = ?");
        $stmt->execute([$newSolved, $newScore, $row['id']]);
    } else {
        $stmt = $pdo->prepare("INSERT INTO user_progress (user_id, lesson_id, score, solved, created_at, updated_at) VALUES (?, ?, ?, ?, NOW(), NOW())");
        $stmt->execute([$uid, $lessonId, $score, $solved]);
    }

    // Update aggregated user points in users table (optional): sum of scores in user_progress
    try{
        $stmt = $pdo->prepare("SELECT SUM(score) as total FROM user_progress WHERE user_id = ?");
        $stmt->execute([$uid]);
        $sum = intval($stmt->fetchColumn() ?: 0);
        $stmt = $pdo->prepare("UPDATE users SET points = ? WHERE id = ?");
        $stmt->execute([$sum, $uid]);
    } catch(Exception $e){
        // ignore if users table columns differ
    }

    jsonResponse(['ok'=>true]);
}

if($action === 'get_profile'){
    if(!isset($_SESSION['user_id'])){
        jsonResponse(['ok'=>true,'user'=>null]);
    }
    if(!$pdo) jsonResponse(['ok'=>false,'error'=>'Database not available.']);
    $uid = $_SESSION['user_id'];
    $stmt = $pdo->prepare("SELECT id, email, points, created_at FROM users WHERE id = ?");
    $stmt->execute([$uid]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    // fetch progress
    $stmt = $pdo->prepare("SELECT lesson_id, score, solved, updated_at FROM user_progress WHERE user_id = ?");
    $stmt->execute([$uid]);
    $progress = $stmt->fetchAll(PDO::FETCH_ASSOC);
    jsonResponse(['ok'=>true,'user'=>$user,'progress'=>$progress]);
}

// Default: serve HTML app
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width,initial-scale=1" />
<title>CodeSeed — Learn to Code Interactively</title>
<link rel="preconnect" href="https://cdnjs.cloudflare.com" crossorigin>
<style>
/* Basic responsive layout and styling */
:root{
  --accent:#2b8aef;
  --muted:#6b7280;
  --bg:#f6f8fb;
  --card:#ffffff;
}
*{box-sizing:border-box}
body{font-family:Inter,Segoe UI,Roboto,Helvetica,Arial,sans-serif;margin:0;background:var(--bg);color:#111}
.header{display:flex;justify-content:space-between;align-items:center;padding:18px 24px;background:linear-gradient(90deg,#fff,#f7fbff);border-bottom:1px solid #e6eef9}
.brand{display:flex;gap:12px;align-items:center}
.logo{width:44px;height:44px;border-radius:10px;background:var(--accent);display:flex;align-items:center;justify-content:center;color:#fff;font-weight:700;font-size:20px}
.container{max-width:1100px;margin:28px auto;padding:0 16px}
.grid{display:grid;grid-template-columns:340px 1fr;gap:18px}
.card{background:var(--card);padding:16px;border-radius:10px;box-shadow:0 6px 18px rgba(30,40,80,0.06)}
.lesson-item{padding:10px;border-radius:8px;cursor:pointer;border:1px solid transparent}
.lesson-item:hover{background:#f5f8ff;border-color:#dbeeff}
.lesson-item.active{background:#eaf4ff;border-color:#bfe0ff}
.top-controls{display:flex;gap:10px;align-items:center}
.btn{background:var(--accent);color:#fff;padding:8px 12px;border-radius:8px;border:none;cursor:pointer}
.btn.ghost{background:transparent;color:var(--accent);border:1px solid var(--accent)}
.small{padding:6px 8px;font-size:14px}
.editor-wrap{height:420px;border-radius:8px;overflow:hidden;border:1px solid #e6eef9}
.hint{background:#fffbe6;border:1px solid #fff0b3;padding:8px;border-radius:6px;color:#7a5b00;margin-top:8px}
.progress-bar{height:10px;background:#e6eef9;border-radius:6px;overflow:hidden}
.progress-inner{height:100%;background:linear-gradient(90deg,var(--accent),#8ec5ff)}
.badges{display:flex;gap:8px;flex-wrap:wrap;margin-top:12px}
.badge{background:#fff;border:1px solid #e6eef9;padding:6px 8px;border-radius:6px;color:var(--muted);font-size:13px}
.footer{padding:20px;text-align:center;color:var(--muted);font-size:14px}
@media(max-width:900px){
  .grid{grid-template-columns:1fr;gap:12px}
  .lesson-list{order:2}
  .editor-area{order:1}
}
</style>

<!-- ACE Editor CDN -->
<script src="https://cdnjs.cloudflare.com/ajax/libs/ace/1.15.0/ace.js" integrity="" crossorigin="anonymous"></script>
</head>
<body>
<header class="header">
  <div class="brand">
    <div class="logo">CS</div>
    <div>
      <div style="font-weight:700;font-size:18px">CodeSeed</div>
      <div style="font-size:13px;color:var(--muted)">Interactive coding lessons — beginner friendly</div>
    </div>
  </div>

  <div class="top-controls">
    <div id="user-area"></div>
    <button class="btn ghost small" onclick="showLanding()">Home</button>
  </div>
</header>

<main class="container">
  <div id="app-root">
    <!-- Landing -->
    <section id="landing" class="card" style="display:block;">
      <h2>Learn to code — step by step</h2>
      <p style="color:var(--muted)">Interactive, beginner-friendly JavaScript lessons with instant feedback, hints, and rewards. No installs — everything runs in your browser.</p>
      <div style="display:flex;gap:10px;margin-top:12px">
        <button class="btn" onclick="enterApp()">Start learning — it's free</button>
        <button class="btn ghost" onclick="showSignup()">Sign up</button>
      </div>
      <hr style="margin:18px 0">
      <div style="display:flex;gap:16px;flex-wrap:wrap">
        <div style="flex:1;min-width:260px" class="card">
          <h4 style="margin:6px 0">Interactive Editor</h4>
          <p style="margin:6px 0;color:var(--muted)">Write code, run it, and get instant pass/fail tests.</p>
        </div>
        <div style="flex:1;min-width:260px" class="card">
          <h4 style="margin:6px 0">Structured Lessons</h4>
          <p style="margin:6px 0;color:var(--muted)">Short bite-sized exercises designed for beginners.</p>
        </div>
        <div style="flex:1;min-width:260px" class="card">
          <h4 style="margin:6px 0">Gamified Progress</h4>
          <p style="margin:6px 0;color:var(--muted)">Earn points and badges as you complete lessons.</p>
        </div>
      </div>
    </section>

    <!-- App -->
    <section id="app" style="display:none;">
      <div class="grid">
        <aside class="card lesson-list">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px">
            <div>
              <div style="font-weight:700">Lessons</div>
              <div style="font-size:13px;color:var(--muted)" id="lesson-count"></div>
            </div>
            <div>
              <div id="points-display" style="text-align:right;font-weight:600">Points: 0</div>
              <div style="font-size:12px;color:var(--muted)" id="level-display">Level: 1</div>
            </div>
          </div>
          <div id="lessons-container" style="display:flex;flex-direction:column;gap:8px"></div>

          <div style="margin-top:12px">
            <div style="font-size:13px;color:var(--muted)">Badges</div>
            <div class="badges" id="badges-container"></div>
          </div>
        </aside>

        <section class="card editor-area">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">
            <div>
              <div id="lesson-title" style="font-weight:700">Loading...</div>
              <div id="lesson-desc" style="font-size:13px;color:var(--muted)">...</div>
            </div>
            <div style="display:flex;gap:8px;align-items:center">
              <button class="btn small" onclick="runUserCode()">Run & Test</button>
              <button class="btn ghost small" onclick="showHint()">Hint</button>
              <button class="btn ghost small" onclick="showSolution()">Solution</button>
            </div>
          </div>

          <div class="editor-wrap" id="editor"></div>

          <div style="margin-top:8px;display:flex;gap:10px;align-items:center">
            <div style="flex:1">
              <div style="font-size:13px;color:var(--muted)">Output / Test results</div>
              <div id="output" class="card" style="margin-top:8px;min-height:60px;background:#fcfdff;color:#111"></div>
            </div>
            <div style="width:240px">
              <div style="font-size:13px;color:var(--muted)">Progress</div>
              <div style="margin-top:8px" class="card">
                <div class="progress-bar"><div class="progress-inner" id="progress-inner" style="width:0%"></div></div>
                <div id="progress-text" style="font-size:13px;color:var(--muted);margin-top:6px">0 / 0 lessons completed</div>
              </div>
            </div>
          </div>

        </section>
      </div>
    </section>

    <!-- Auth modal simplified -->
    <section id="auth" class="card" style="display:none;margin-top:18px">
      <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:center">
        <div style="flex:1;min-width:220px">
          <h3 id="auth-title">Sign up</h3>
          <div style="font-size:13px;color:var(--muted)" id="auth-desc">Create an account to save progress across devices.</div>
          <div style="margin-top:10px">
            <input id="auth-email" placeholder="Email" style="width:100%;padding:8px;border-radius:6px;border:1px solid #e6eef9;margin-bottom:6px">
            <input id="auth-password" placeholder="Password" type="password" style="width:100%;padding:8px;border-radius:6px;border:1px solid #e6eef9;margin-bottom:6px">
            <div style="display:flex;gap:8px">
              <button class="btn" onclick="submitAuth()">Submit</button>
              <button class="btn ghost" onclick="toggleAuthMode()">Switch to login</button>
            </div>
            <div id="auth-msg" style="margin-top:8px;color:var(--muted)"></div>
          </div>
        </div>

        <div style="flex:1;min-width:220px">
          <h4>Why sign up?</h4>
          <ul style="color:var(--muted)">
            <li>Save progress</li>
            <li>Earn points and badges</li>
            <li>Return where you left off</li>
          </ul>
        </div>
      </div>
    </section>

  </div>

</main>

<footer class="footer">
  Built with ❤️ — Practice coding a little every day.
  <?php if(isset($dbError)): ?><div style="color:#c00;margin-top:6px;font-size:12px">DB connection error: <?php echo htmlspecialchars($dbError); ?></div><?php endif; ?>
</footer>

<script>
/* ======= Client-side app ======= */
let LESSONS = [];
let currentLesson = null;
let editor = null;
let user = null;
let progress = {}; // lessonId -> {score, solved}
let points = 0;

function $(id){return document.getElementById(id);}

async function api(action, data = {}) {
    let form = new FormData();
    form.append('action', action);
    for(const k in data) form.append(k, data[k]);
    const res = await fetch('index.php', {method:'POST', body: form});
    return res.json();
}

async function fetchJSON(action, params = {}) {
    const qs = new URLSearchParams(Object.assign({action}, params));
    const res = await fetch('index.php?' + qs.toString());
    return res.json();
}

async function enterApp(){
    $('landing').style.display = 'none';
    $('app').style.display = 'block';
    $('auth').style.display = 'none';
    await loadLessons();
    await loadProfile();
    initEditor();
}

function showLanding(){
    $('landing').style.display = 'block';
    $('app').style.display = 'none';
    $('auth').style.display = 'none';
}

function showSignup(){
    $('auth-title').innerText = 'Sign up';
    $('auth-desc').innerText = 'Create an account to save progress across devices.';
    $('auth').style.display = 'block';
    $('landing').style.display = 'none';
    $('app').style.display = 'none';
    authMode = 'signup';
    $('auth-msg').innerText = '';
}

let authMode = 'signup';
function toggleAuthMode(){
    authMode = authMode === 'signup' ? 'login' : 'signup';
    $('auth-title').innerText = authMode === 'signup' ? 'Sign up' : 'Login';
    $('auth-desc').innerText = authMode === 'signup' ? 'Create an account to save progress across devices.' : 'Welcome back — login to continue your progress.';
    $('auth-msg').innerText = '';
}

async function submitAuth(){
    const email = $('auth-email').value.trim();
    const password = $('auth-password').value;
    if(!email || !password){ $('auth-msg').innerText = 'Email and password required'; return; }
    $('auth-msg').innerText = '...';

    try{
        const res = await api(authMode === 'signup' ? 'signup' : 'login', {email, password});
        if(!res.ok){ $('auth-msg').innerText = res.error || 'Error'; return; }
        user = res.user;
        $('auth').style.display = 'none';
        $('landing').style.display = 'none';
        $('app').style.display = 'block';
        await loadProfile();
        updateUserArea();
    }catch(e){
        $('auth-msg').innerText = 'Network error';
    }
}

async function loadLessons(){
    const res = await fetchJSON('get_lessons');
    if(res.ok){
        LESSONS = res.lessons;
        renderLessonList();
        $('lesson-count').innerText = `${LESSONS.length} lessons`;
    }
}

function renderLessonList(){
    const container = $('lessons-container');
    container.innerHTML = '';
    LESSONS.forEach(l=>{
        const div = document.createElement('div');
        div.className = 'lesson-item';
        div.id = 'lesson-'+l.id;
        div.innerHTML = `<div style="display:flex;justify-content:space-between;align-items:center">
            <div><strong>${l.title}</strong><div style="font-size:13px;color:var(--muted)">${l.description}</div></div>
            <div style="text-align:right"><div style="font-weight:700">${l.points} pts</div></div>
        </div>`;
        div.onclick = ()=>selectLesson(l.id);
        container.appendChild(div);
    });
    // select first
    if(LESSONS.length) selectLesson(LESSONS[0].id);
}

async function loadProfile(){
    const res = await fetchJSON('get_profile');
    if(!res.ok){ console.warn(res.error); return; }
    if(res.user === null){ user = null; updateUserArea(); return; }
    user = res.user;
    updateUserArea();
    // build progress map
    progress = {};
    (res.progress || []).forEach(p=>{
        progress[p.lesson_id] = {score: parseInt(p.score), solved: p.solved==1};
    });
    points = user.points ? parseInt(user.points) : 0;
    updateProgressUI();
}

function updateUserArea(){
    const ua = $('user-area');
    if(user){
        ua.innerHTML = `<div style="text-align:right">
            <div style="font-weight:600">${user.email}</div>
            <div style="font-size:13px;color:var(--muted)">Points: ${user.points || 0}</div>
            <div style="margin-top:6px"><button class="btn ghost small" onclick="logout()">Logout</button></div>
        </div>`;
    } else {
        ua.innerHTML = `<button class="btn small" onclick="showSignup()">Sign up / Login</button>`;
    }
}

async function logout(){
    const res = await fetch('index.php?action=logout');
    const json = await res.json();
    if(json.ok){
        user = null;
        progress = {};
        points = 0;
        updateUserArea();
        updateProgressUI();
        showLanding();
    }
}

/* ===== Editor & run ===== */
function initEditor(){
    if(editor) return;
    editor = ace.edit("editor", {mode:"ace/mode/javascript", theme:"ace/theme/chrome"});
    editor.set
