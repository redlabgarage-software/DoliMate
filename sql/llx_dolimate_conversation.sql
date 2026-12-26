-- Copyright (C) 2026       Elias Kortesalmi
--
-- This program is free software: you can redistribute it and/or modify
-- it under the terms of the GNU General Public License as published by
-- the Free Software Foundation, either version 3 of the License, or
-- (at your option) any later version.
--
-- This program is distributed in the hope that it will be useful,
-- but WITHOUT ANY WARRANTY; without even the implied warranty of
-- MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
-- GNU General Public License for more details.
--
-- You should have received a copy of the GNU General Public License
-- along with this program.  If not, see <https://www.gnu.org/licenses/>.

CREATE TABLE llx_dolimate_conversation (
	rowid INT AUTO_INCREMENT PRIMARY KEY,
	conversation_id VARCHAR(64) NOT NULL,
	entity INT DEFAULT 1 NOT NULL,
	fk_user INT NOT NULL,
	title VARCHAR(255) NOT NULL DEFAULT '',
	date_creation DATETIME NOT NULL,
	date_updated DATETIME NOT NULL
) ENGINE=innodb;

ALTER TABLE llx_dolimate_conversation ADD UNIQUE INDEX uk_dolimate_conversation_entity_user_conv (entity, fk_user, conversation_id);
ALTER TABLE llx_dolimate_conversation ADD INDEX idx_dolimate_conversation_entity_user_updated (entity, fk_user, date_updated);
