-- wrk Lua 脚本：进度上报 POST 请求
-- wrk 4.x 不支持 -d 传 body，POST body 必须通过脚本的 request() 方法
wrk.method = "POST"
wrk.body   = '{"user_id":1,"course_id":1,"chapter_id":1,"progress_percent":42,"last_position":1234}'
wrk.headers["Content-Type"] = "application/json"
