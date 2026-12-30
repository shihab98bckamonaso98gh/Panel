-- RTX SMS: separate Test-role account
-- Username: test
-- Password: test
-- Role: test
-- Run database/migrations/test_role_upgrade.sql first.

INSERT INTO `users` (`username`,`password`,`email`,`role`,`parent_id`,`status`,`api_token`)
SELECT 'test', SHA2(CONCAT('mbc_sms_secure_salt_2024','test'),256), 'test@rtxsms.local', 'test',
       NULL, 'active', SHA2(CONCAT('rtx_test_',UUID(),NOW()),256)
WHERE NOT EXISTS (SELECT 1 FROM `users` WHERE `username`='test');

INSERT INTO `user_profiles` (`user_id`,`full_name`,`timezone`)
SELECT u.id,'Test Account','UTC'
FROM `users` u
LEFT JOIN `user_profiles` p ON p.user_id=u.id
WHERE u.username='test' AND u.role='test' AND p.user_id IS NULL;

INSERT INTO `user_balances` (`user_id`,`currency`,`balance`)
SELECT u.id,'USD',0 FROM `users` u LEFT JOIN `user_balances` b ON b.user_id=u.id AND b.currency='USD'
WHERE u.username='test' AND u.role='test' AND b.id IS NULL;
INSERT INTO `user_balances` (`user_id`,`currency`,`balance`)
SELECT u.id,'EUR',0 FROM `users` u LEFT JOIN `user_balances` b ON b.user_id=u.id AND b.currency='EUR'
WHERE u.username='test' AND u.role='test' AND b.id IS NULL;
INSERT INTO `user_balances` (`user_id`,`currency`,`balance`)
SELECT u.id,'GBP',0 FROM `users` u LEFT JOIN `user_balances` b ON b.user_id=u.id AND b.currency='GBP'
WHERE u.username='test' AND u.role='test' AND b.id IS NULL;
